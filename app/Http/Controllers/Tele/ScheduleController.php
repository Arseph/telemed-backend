<?php

namespace App\Http\Controllers\Tele;

use App\Http\Controllers\Controller;
use App\Models\PendingMeeting;
use App\Models\PhysicianAvailability;
use App\Models\PhysicianDayOff;
use App\Models\Teleconsult;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PhysicianScheduleService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Physician availability (weekly hours + days off) and the slot / physician
 * lookups the request form uses.
 */
class ScheduleController extends Controller
{
    /** users.level values that may edit any physician's schedule. */
    private const MANAGER_LEVELS = ['superadmin', 'admin'];

    public function __construct(private PhysicianScheduleService $schedule) {}

    /** Weekly hours and upcoming days off of the target physician (self, or ?user_id for a manager). */
    public function show(Request $request)
    {
        $target = $this->targetPhysician($request);

        return response()->json([
            'physician' => $this->physicianSummary($target),
            'slot_lengths' => PhysicianScheduleService::SLOT_LENGTHS,
            'availability' => PhysicianAvailability::where('user_id', $target->id)
                ->orderBy('day_of_week')->orderBy('start_time')
                ->get(['id', 'day_of_week', 'start_time', 'end_time', 'slot_minutes'])
                ->map(fn ($b) => [
                    'id' => $b->id,
                    'day_of_week' => $b->day_of_week,
                    'start_time' => substr($b->start_time, 0, 5),
                    'end_time' => substr($b->end_time, 0, 5),
                    'slot_minutes' => $b->slot_minutes,
                ]),
            'days_off' => PhysicianDayOff::where('user_id', $target->id)
                ->where('date', '>=', Carbon::today()->toDateString())
                ->orderBy('date')->orderBy('start_time')
                ->get()
                ->map(fn ($d) => $this->dayOffRow($d)),
        ]);
    }

    /** Replace the physician's weekly hours with the submitted blocks. */
    public function saveAvailability(Request $request)
    {
        $target = $this->targetPhysician($request);

        $data = $request->validate([
            'blocks' => ['present', 'array', 'max:50'],
            'blocks.*.day_of_week' => ['required', 'integer', 'between:0,6'],
            'blocks.*.start_time' => ['required', 'date_format:H:i'],
            'blocks.*.end_time' => ['required', 'date_format:H:i'],
            'blocks.*.slot_minutes' => ['required', 'integer', 'in:' . implode(',', PhysicianScheduleService::SLOT_LENGTHS)],
        ]);

        $blocks = collect($data['blocks']);
        $this->assertBlocksValid($blocks);

        DB::transaction(function () use ($target, $blocks) {
            PhysicianAvailability::where('user_id', $target->id)->delete();
            foreach ($blocks as $b) {
                PhysicianAvailability::create([
                    'user_id' => $target->id,
                    'day_of_week' => $b['day_of_week'],
                    'start_time' => $b['start_time'],
                    'end_time' => $b['end_time'],
                    'slot_minutes' => $b['slot_minutes'],
                ]);
            }
        });

        return $this->show($request);
    }

    /**
     * Mark the physician unavailable for a whole date or a time range on it
     * (leave, holiday, emergency). New requests are blocked for that window.
     * Accepted teleconsults inside it (not yet started) go back to the
     * physician's Pending queue on hold, and Pending requests holding a slot in
     * it can no longer be accepted at that time: the physician must accept each
     * at another time or reject it. Requesters are notified.
     *
     * With dry_run=1 nothing is saved; the response lists what would be affected.
     */
    public function addDayOff(Request $request)
    {
        $target = $this->targetPhysician($request);

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['nullable', 'required_with:end_time', 'date_format:H:i'],
            'end_time' => ['nullable', 'required_with:start_time', 'date_format:H:i', 'after:start_time'],
            // Copied into request remarks (varchar 255) after "Physician unavailable: "
            'reason' => ['nullable', 'string', 'max:230'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $from = $data['start_time'] ?? null;
        $to = $data['end_time'] ?? null;

        if ($request->boolean('dry_run')) {
            $affected = $this->affectedBy($target, $data['date'], $from, $to);

            return response()->json(['dry_run' => true, 'affected' => $this->describeAffected($affected)]);
        }

        [$dayOff, $affected] = DB::transaction(function () use ($target, $data, $from, $to) {
            // Same per-physician lock as booking and accepting, so nothing slips
            // into the window between reading what is affected and saving it
            User::whereKey($target->id)->lockForUpdate()->first();
            $affected = $this->affectedBy($target, $data['date'], $from, $to);

            $dayOff = PhysicianDayOff::create([
                'user_id' => $target->id,
                'date' => $data['date'],
                'start_time' => $from,
                'end_time' => $to,
                'reason' => $data['reason'] ?? null,
            ]);

            // Accepted, not yet started: back to the physician's Pending queue
            $held = collect();
            foreach ($affected['accepted'] as $tc) {
                // Only if it still hasn't started
                $changed = Teleconsult::whereKey($tc->id)
                    ->whereRaw('COALESCE(is_started, 0) = 0')
                    ->whereRaw('COALESCE(is_finished, 0) = 0')
                    ->update(['on_hold' => 1]);
                if (!$changed) {
                    continue;
                }
                $held->push($tc);

                $fields = [
                    'status' => 'Pending',
                    'sched_date' => Carbon::parse($tc->date_meeting)->toDateString(),
                    'sched_from' => substr($tc->from_time, 0, 5),
                    'sched_to' => substr($tc->to_time, 0, 5),
                    'remarks' => 'Physician unavailable' . (!empty($data['reason']) ? ': ' . $data['reason'] : ''),
                ];
                $pending = PendingMeeting::where('meet_id', $tc->id)->where('status', 'Accept')->first();
                if ($pending) {
                    $pending->update($fields);
                } else {
                    // Teleconsults created before requests were tracked have no request row
                    PendingMeeting::create($fields + [
                        'user_id' => $tc->user_id,
                        'doctor_id' => $tc->doctor_id,
                        'facility_id' => $target->facility_id,
                        'tele_cate_id' => $target->doc_cat_id,
                        'patient_id' => $tc->patient_id,
                        'title' => $tc->title,
                        'meet_id' => $tc->id,
                    ]);
                }
            }

            return [$dayOff, ['accepted' => $held, 'pending' => $affected['pending']]];
        });

        $doctorName = trim('Dr. ' . $target->fname . ' ' . $target->lname);
        $notifier = app(NotificationService::class);
        foreach ($affected['accepted'] as $tc) {
            $notifier->notify((int) $tc->user_id, 'reconfirm', 'Teleconsultation needs to be re-confirmed', $doctorName . ' is unavailable at the scheduled time and will confirm a new time or reply.', '/homes?tab=requests', ['meet_id' => $tc->id]);
        }
        foreach ($affected['pending'] as $p) {
            $notifier->notify((int) $p->user_id, 'unavailable', 'Requested time no longer available', $doctorName . ' will confirm a new time or reply.', '/homes?tab=requests', ['request_id' => $p->id]);
        }

        return response()->json([
            'day_off' => $this->dayOffRow($dayOff),
            'affected' => $this->describeAffected($affected),
        ]);
    }

    /** Accepted (not started) teleconsults and Pending requests inside the window. */
    private function affectedBy(User $doctor, string $date, ?string $from, ?string $to): array
    {
        $overlaps = function ($start, $end) use ($from, $to) {
            if (!$from || !$to || !$start || !$end) {
                return true;
            }

            return substr($start, 0, 5) < $to && $from < substr($end, 0, 5);
        };

        $accepted = Teleconsult::with('patient')
            ->where('doctor_id', $doctor->id)
            ->whereDate('date_meeting', $date)
            ->whereRaw('COALESCE(is_started, 0) = 0')
            ->whereRaw('COALESCE(is_finished, 0) = 0')
            ->get()
            ->filter(fn ($tc) => $overlaps($tc->from_time, $tc->to_time))
            ->values();

        $pending = PendingMeeting::with('patient')
            ->where('doctor_id', $doctor->id)
            ->where('status', 'Pending')
            ->whereDate('sched_date', $date)
            ->get()
            ->filter(fn ($p) => $overlaps($p->sched_from, $p->sched_to))
            ->values();

        return ['accepted' => $accepted, 'pending' => $pending];
    }

    private function describeAffected(array $affected): array
    {
        $patient = fn ($m) => $m->patient ? trim($m->patient->pat_fname . ' ' . $m->patient->pat_lname) : null;

        return [
            'accepted' => $affected['accepted']->map(fn ($tc) => [
                'id' => $tc->id,
                'title' => $tc->title,
                'patient' => $patient($tc),
                'date' => Carbon::parse($tc->date_meeting)->toDateString(),
                'from' => substr($tc->from_time, 0, 5),
                'to' => substr($tc->to_time, 0, 5),
            ])->values(),
            'pending' => $affected['pending']->map(fn ($p) => [
                'id' => $p->id,
                'title' => $p->title,
                'patient' => $patient($p),
                'date' => Carbon::parse($p->sched_date)->toDateString(),
                'from' => substr($p->sched_from, 0, 5),
                'to' => substr($p->sched_to, 0, 5),
            ])->values(),
        ];
    }

    private function dayOffRow(PhysicianDayOff $d): array
    {
        return [
            'id' => $d->id,
            'date' => $d->date->toDateString(),
            'start_time' => $d->start_time ? substr($d->start_time, 0, 5) : null,
            'end_time' => $d->end_time ? substr($d->end_time, 0, 5) : null,
            'reason' => $d->reason,
        ];
    }


    public function removeDayOff(Request $request, int $id)
    {
        $dayOff = PhysicianDayOff::findOrFail($id);
        $user = $request->user();
        if ($dayOff->user_id !== $user->id && !$this->isManager($user)) {
            abort(403, 'You can only change your own schedule.');
        }
        $dayOff->delete();

        return response()->json(['message' => 'Day off removed.']);
    }

    /** Free and taken slots of a physician on a date, plus the dates that still have openings. */
    public function slots(Request $request)
    {
        $data = $request->validate([
            'doctor_id' => ['required', 'integer'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'ignore_pending_id' => ['nullable', 'integer'],
        ]);

        $doctor = $this->findPhysician((int) $data['doctor_id']);
        $dates = $this->schedule->availableDates($doctor->id);
        $date = $data['date'] ?? ($dates[0] ?? null);

        return response()->json([
            'doctor_id' => $doctor->id,
            'available_dates' => $dates,
            'date' => $date,
            'slots' => $date ? $this->schedule->slotsFor($doctor->id, $date, $data['ignore_pending_id'] ?? null) : [],
            'horizon_days' => PhysicianScheduleService::HORIZON_DAYS,
        ]);
    }

    /**
     * Read-only view of one physician's schedule for any signed-in user (the
     * Physicians page): weekly hours, upcoming days off (dates only, no reason)
     * and the next free slot.
     */
    public function physicianSchedule(int $id)
    {
        $doctor = $this->findPhysician($id);

        return response()->json([
            'physician' => $this->physicianSummary($doctor) + [
                'next_available' => $this->schedule->nextAvailableFor([$doctor->id])[$doctor->id] ?? null,
            ],
            'availability' => PhysicianAvailability::where('user_id', $doctor->id)
                ->orderBy('day_of_week')->orderBy('start_time')
                ->get(['day_of_week', 'start_time', 'end_time', 'slot_minutes'])
                ->map(fn ($b) => [
                    'day_of_week' => $b->day_of_week,
                    'start_time' => substr($b->start_time, 0, 5),
                    'end_time' => substr($b->end_time, 0, 5),
                    'slot_minutes' => $b->slot_minutes,
                ]),
            'days_off' => PhysicianDayOff::where('user_id', $doctor->id)
                ->whereBetween('date', [Carbon::today()->toDateString(), Carbon::today()->addDays(PhysicianScheduleService::HORIZON_DAYS)->toDateString()])
                ->orderBy('date')->orderBy('start_time')
                ->get()
                // Dates and times only: the reason stays between the physician and admins
                ->map(fn ($d) => [
                    'date' => $d->date->toDateString(),
                    'start_time' => $d->start_time ? substr($d->start_time, 0, 5) : null,
                    'end_time' => $d->end_time ? substr($d->end_time, 0, 5) : null,
                ]),
            'horizon_days' => PhysicianScheduleService::HORIZON_DAYS,
        ]);
    }

    /**
     * Physicians with their next free slot. Filters: facility_id, cat_id.
     * By default only physicians with an opening are returned; all=1 also returns
     * those without (managers use this to pick whose schedule to edit).
     */
    public function availablePhysicians(Request $request)
    {
        $data = $request->validate([
            'facility_id' => ['nullable', 'integer'],
            'cat_id' => ['nullable', 'integer'],
            'all' => ['nullable', 'boolean'],
        ]);

        $physicians = $this->physicianQuery()
            ->when($data['facility_id'] ?? null, fn ($q, $v) => $q->where('users.facility_id', $v))
            ->when($data['cat_id'] ?? null, fn ($q, $v) => $q->where('users.doc_cat_id', $v))
            ->where('users.id', '!=', $request->user()->id)
            ->with(['facility:id,facilityname', 'doccat:id,category_name'])
            ->orderBy('lname')
            ->get(['users.id', 'fname', 'mname', 'lname', 'title', 'designation', 'picture', 'facility_id', 'doc_cat_id']);

        $next = $this->schedule->nextAvailableFor($physicians->pluck('id')->all());

        $rows = $physicians
            ->map(fn ($u) => $this->physicianSummary($u) + ['next_available' => $next[$u->id] ?? null])
            ->when(!($data['all'] ?? false), fn ($c) => $c->filter(fn ($r) => $r['next_available'] !== null))
            ->sortBy(fn ($r) => $r['next_available'] ? $r['next_available']['date'] . ' ' . $r['next_available']['from'] : '9999')
            ->values();

        return response()->json($rows);
    }

    private function physicianQuery()
    {
        return PhysicianScheduleService::physicianQuery();
    }

    private function findPhysician(int $id): User
    {
        $doctor = $this->physicianQuery()->find($id);
        abort_if(!$doctor, 404, 'Physician not found.');

        return $doctor;
    }

    /** The physician whose schedule is being read or edited. */
    private function targetPhysician(Request $request): User
    {
        $user = $request->user();
        $targetId = (int) ($request->input('user_id') ?: $user->id);

        if ($targetId !== $user->id && !$this->isManager($user)) {
            abort(403, 'You can only change your own schedule.');
        }

        return $this->findPhysician($targetId);
    }

    private function isManager(User $user): bool
    {
        return in_array($user->level, self::MANAGER_LEVELS, true);
    }

    private function physicianSummary(User $u): array
    {
        $u->loadMissing(['facility:id,facilityname', 'doccat:id,category_name']);

        return [
            'id' => $u->id,
            'name' => trim(implode(' ', array_filter([$u->fname, $u->mname, $u->lname]))),
            'title' => $u->title,
            'designation' => $u->designation,
            'picture' => $u->picture,
            'facility' => $u->facility ? ['id' => $u->facility->id, 'name' => $u->facility->facilityname] : null,
            'category' => $u->doccat ? ['id' => $u->doccat->id, 'name' => $u->doccat->category_name] : null,
        ];
    }

    /** Blocks on the same day may not overlap and must fit at least one slot. */
    private function assertBlocksValid($blocks): void
    {
        $errors = [];
        foreach ($blocks as $i => $b) {
            $len = (int) Carbon::parse($b['start_time'])->diffInMinutes(Carbon::parse($b['end_time']), false);
            if ($len <= 0) {
                $errors["blocks.$i.end_time"] = 'The end time must be after the start time.';
            } elseif ($len < $b['slot_minutes']) {
                $errors["blocks.$i.end_time"] = "The block must be at least {$b['slot_minutes']} minutes long.";
            }
        }

        foreach ($blocks->groupBy('day_of_week') as $dayBlocks) {
            $sorted = $dayBlocks->sortBy('start_time')->values();
            for ($i = 1; $i < $sorted->count(); $i++) {
                if ($sorted[$i]['start_time'] < $sorted[$i - 1]['end_time']) {
                    $idx = $blocks->search($sorted[$i]);
                    $errors["blocks.$idx.start_time"] = 'This block overlaps another block on the same day.';
                }
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
