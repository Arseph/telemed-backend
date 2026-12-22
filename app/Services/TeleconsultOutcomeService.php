<?php

namespace App\Services;

use App\Models\PendingMeeting;
use App\Models\Teleconsult;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What happens to an accepted teleconsult that does not start:
 *
 * - Late: LATE_MINUTES after its time and not started, the physician is nudged
 *   and the requester told they were (once per consult).
 * - Missed: MISSED_HOURS after its time and still not started, it is cancelled.
 *   Its request turns Declined, so the requester sees why under My Requests and
 *   can use "Request again".
 * - Busy: while the physician is in another call, nothing is cancelled and the
 *   physician is not nudged; the requester is told they are in another
 *   consultation. A call that ran past the time restarts the MISSED_HOURS clock
 *   from its end (deadlineFor).
 * - Can't start (physician) / Cancel (requester): cancelled before it starts,
 *   with a reason. The physician may instead move it back to their Pending
 *   queue (on hold) to pick another time, as a day off does.
 *
 * - Abandoned: started but never ended (browser closed without End), it is
 *   finished BUSY_WINDOW_HOURS after it started (closeAbandoned).
 *
 * And to one that started:
 *
 * - Leave for now (physician): paused, the requester told why; Resume (Start)
 *   picks it up. Not resumed that day, it is closed as interrupted (closePaused).
 * - Continue another day (physician): back to their Pending queue to re-confirm
 *   a time, forms kept (leave).
 * - Requester never joins: reminded after WAITING_NUDGE_MINUTES; the physician
 *   may close it as "Requester didn't join" after NO_SHOW_MINUTES, and it is
 *   closed so after NO_SHOW_AUTO_MINUTES (markNoShow, closeNoShows).
 *
 * outcome records how each one ended: completed, no_show, interrupted, missed,
 * cancelled or auto_closed.
 *
 * Every change is a conditional update on a not-started row, so a start, a
 * cancel and the scheduler can race without both winning.
 */
class TeleconsultOutcomeService
{
    public const LATE_MINUTES = 15;

    public const MISSED_HOURS = 2;

    /** A started, unended call counts as "physician busy" only if it began this recently. */
    public const BUSY_WINDOW_HOURS = 4;

    /** Consults missed longer ago than this are closed without a notification. */
    private const NOTIFY_WITHIN_HOURS = 24;

    /**
     * Only consults whose time is this recent are ever closed as missed. Older
     * not-started rows are history from before this feature (older flows did not
     * always set is_started / is_finished, so some of them did take place) and
     * are left exactly as they are.
     */
    private const CLOSE_WITHIN_HOURS = 48;

    public const MISSED_REMARK = 'The physician did not start the teleconsultation within ' . self::MISSED_HOURS . ' hours of its time. Please request another time.';

    /** The physician started and the requester has not joined: they are reminded after this. */
    public const WAITING_NUDGE_MINUTES = 5;

    /** ...the physician may close it as "Requester didn't join" after this... */
    public const NO_SHOW_MINUTES = 10;

    /** ...and it is closed that way automatically after this. */
    public const NO_SHOW_AUTO_MINUTES = 30;

    public const NO_SHOW_REMARK = 'The requester did not join the teleconsultation. Please request another time.';

    public const INTERRUPTED_REMARK = 'The physician left the teleconsultation and did not return that day. Please request another time.';

    public const LEFT_PREFIX = 'Physician had to leave the call: ';

    /** Outcomes after which the physician may still write their notes in the forms. */
    public const NOTES_AFTER = ['no_show'];

    private const RELATIONS = ['doctor:id,fname,lname', 'encoded:id,facility_id', 'encoded.facility:id,facilityname'];

    public function __construct(private NotificationService $notifier) {}

    /**
     * Put an accepted, not started teleconsult back in the physician's Pending
     * queue to be re-confirmed at another time or rejected. Call inside a
     * transaction. False if it started (or was cancelled) in the meantime.
     */
    public function putOnHold(Teleconsult $tc, User $doctor, string $remarks): bool
    {
        $changed = Teleconsult::whereKey($tc->id)
            ->whereRaw('COALESCE(is_started, 0) = 0')
            ->whereRaw('COALESCE(is_finished, 0) = 0')
            ->update(['on_hold' => 1]);
        if (!$changed) {
            return false;
        }
        $this->backToPending($tc, $doctor, $remarks);

        return true;
    }

    /**
     * The teleconsult's request goes back to Pending (a re-confirmation), at the
     * same time, for the physician to accept at another time or reject. Same
     * row, so its forms are kept.
     */
    private function backToPending(Teleconsult $tc, User $doctor, string $remarks): void
    {
        $fields = [
            'status' => 'Pending',
            'sched_date' => Carbon::parse($tc->date_meeting)->toDateString(),
            'sched_from' => substr($tc->from_time, 0, 5),
            'sched_to' => substr($tc->to_time, 0, 5),
            'remarks' => mb_substr($remarks, 0, 255),
        ];
        $pending = PendingMeeting::where('meet_id', $tc->id)->where('status', 'Accept')->first();
        if ($pending) {
            $pending->update($fields);
        } else {
            // Teleconsults created before requests were tracked have no request row
            PendingMeeting::create($fields + [
                'user_id' => $tc->user_id,
                'doctor_id' => $tc->doctor_id,
                'facility_id' => $doctor->facility_id,
                'tele_cate_id' => $doctor->doc_cat_id,
                'patient_id' => $tc->patient_id,
                'title' => $tc->title,
                'meet_id' => $tc->id,
            ]);
        }
    }

    /**
     * Cancel (or, physician only, put on hold) a teleconsult that has not started.
     * Returns the outcome for the response; notifies the other participant.
     *
     * @return array{outcome: 'cancelled'|'on_hold', teleconsult: Teleconsult}
     */
    public function cancel(int $id, User $by, string $reason, bool $reschedule): array
    {
        // The messages add their own full stop
        $reason = rtrim(trim($reason), " .");

        [$tc, $byDoctor] = DB::transaction(function () use ($id, $by, $reason, $reschedule) {
            $peek = Teleconsult::withoutGlobalScopes()->find($id);
            if (!$peek || !in_array((int) $by->id, [(int) $peek->doctor_id, (int) $peek->user_id], true)) {
                abort(404, 'Teleconsultation not found.');
            }

            // Same per-physician lock as booking, accepting and days off
            User::whereKey($peek->doctor_id)->lockForUpdate()->first();
            $tc = Teleconsult::withoutGlobalScopes()->lockForUpdate()->find($id);

            if ($tc->isCancelled()) {
                abort(409, 'This teleconsultation was already cancelled.');
            }
            $byDoctor = (int) $by->id === (int) $tc->doctor_id;
            // On hold (waiting for the physician to re-confirm a time): the
            // requester may withdraw it, so they never wait on it indefinitely.
            // The physician answers it from Pending (accept at a new time, or reject).
            if ((int) $tc->on_hold && ($byDoctor || $reschedule)) {
                abort(409, 'This teleconsultation is already waiting for the physician to choose another time.');
            }
            if ((int) $tc->is_finished) {
                abort(409, 'This teleconsultation has already finished.');
            }
            if ((int) $tc->is_started) {
                abort(409, 'This teleconsultation has already started. End it from the call instead.');
            }

            if ($reschedule && !$byDoctor) {
                abort(403, 'Only the physician can move a teleconsultation to another time.');
            }

            if ($reschedule) {
                $this->putOnHold($tc, $by, 'Physician unavailable: ' . $reason);
                $tc->on_hold = 1;

                return [$tc, true];
            }

            $tc->update([
                'cancelled_at' => now(),
                'cancelled_by' => $by->id,
                'cancel_reason' => mb_substr($reason, 0, 255),
                'outcome' => 'cancelled',
            ]);
            // Accept, or Pending when it was waiting to be re-confirmed
            PendingMeeting::where('meet_id', $tc->id)->whereIn('status', ['Accept', 'Pending'])->update([
                'status' => 'Declined',
                'remarks' => mb_substr(($byDoctor ? 'Cancelled by the physician: ' : 'Cancelled by the requester: ') . $reason, 0, 255),
            ]);

            return [$tc, $byDoctor];
        });

        $tc->load(self::RELATIONS);
        $when = $this->when($tc);
        $doctorName = $this->doctorName($tc);
        $facility = $tc->encoded?->facility?->facilityname;

        if ((int) $tc->user_id !== (int) $tc->doctor_id) {
            if ($reschedule) {
                $this->notifier->notify((int) $tc->user_id, 'reconfirm', 'Teleconsultation needs to be re-confirmed', ucfirst($doctorName) . ' can\'t start ' . $tc->title . ' (' . $when . '): ' . $reason . '. They will confirm a new time or reply.', '/homes?tab=requests', ['meet_id' => $tc->id]);
            } elseif ($byDoctor) {
                $this->notifier->notify((int) $tc->user_id, 'cancelled', 'Teleconsultation cancelled', ucfirst($doctorName) . ': ' . $reason . '. ' . $tc->title . ' (' . $when . '). Please request another time.', '/homes?tab=requests', ['meet_id' => $tc->id]);
            } else {
                $this->notifier->notify((int) $tc->doctor_id, 'cancelled', 'Teleconsultation cancelled', ($facility ? $facility . ': ' : '') . $reason . '. ' . $tc->title . ' (' . $when . ').', (int) $tc->on_hold ? '/homes?tab=pending' : '/homes?tab=start', ['meet_id' => $tc->id]);
            }
        }

        return ['outcome' => $reschedule ? 'on_hold' : 'cancelled', 'teleconsult' => $tc];
    }

    /**
     * Every follow-up below for one user's teleconsults, on either side (each Home
     * load). One query and nothing more when none of theirs could need any.
     */
    public function followUpFor(int $userId): void
    {
        $now = Carbon::now();
        $any = Teleconsult::where(fn ($q) => $q->where('doctor_id', $userId)->orWhere('user_id', $userId))
            ->whereRaw('COALESCE(is_finished, 0) = 0')
            // Covers CLOSE_WITHIN_HOURS, plus paused calls of any age (closePaused)
            ->where(fn ($q) => $q->whereBetween(DB::raw('DATE(date_meeting)'), [$now->copy()->subHours(self::CLOSE_WITHIN_HOURS)->toDateString(), $now->toDateString()])
                ->orWhere('start_time', '>', $now->copy()->subHours(self::CLOSE_WITHIN_HOURS))
                ->orWhereNotNull('paused_at'))
            ->exists();
        if (!$any) {
            return;
        }

        $this->closeMissed($userId, $userId);
        $this->nudgeLate($userId, $userId);
        $this->closeAbandoned($userId, $userId);
        $this->closeNoShows($userId, $userId);
        $this->nudgeWaiting($userId, $userId);
        $this->closePaused($userId, $userId);
    }

    /** Nudge physicians whose teleconsult is LATE_MINUTES overdue. Returns how many. */
    public function nudgeLate(?int $doctorId = null, ?int $requesterId = null): int
    {
        $now = Carbon::now();

        // Past MISSED_HOURS only when kept open by the physician's other calls
        $late = $this->notStarted($doctorId, $requesterId)
            ->whereNull('late_notified_at')
            ->whereRaw('TIMESTAMP(DATE(date_meeting), from_time) <= ?', [$now->copy()->subMinutes(self::LATE_MINUTES)])
            ->whereRaw('TIMESTAMP(DATE(date_meeting), from_time) > ?', [$now->copy()->subHours(self::NOTIFY_WITHIN_HOURS)])
            ->get();

        $sent = 0;
        foreach ($late as $tc) {
            $due = $tc->startsAt()->format('g:i A');
            $doctorName = $this->doctorName($tc);
            $toRequester = (int) $tc->user_id !== (int) $tc->doctor_id;

            // In another call: no chime for the physician mid-consultation. The
            // requester is told why (once); the physician's nudge waits for the call to end.
            if ($this->callInProgress((int) $tc->doctor_id, (int) $tc->id)) {
                $claimed = Teleconsult::whereKey($tc->id)->whereNull('busy_notified_at')->whereRaw('COALESCE(is_started, 0) = 0')->update(['busy_notified_at' => $now]);
                if ($claimed && $toRequester) {
                    $this->notifier->notify((int) $tc->user_id, 'late', 'Physician is in another consultation', ucfirst($doctorName) . ' is finishing another teleconsultation and will start ' . $tc->title . ' after it (due ' . $due . '). It is not cancelled while they are in a call.', '/homes?tab=join', ['meet_id' => $tc->id]);
                    $sent++;
                }

                continue;
            }

            // Claim first, so overlapping runs never send twice
            $claimed = Teleconsult::whereKey($tc->id)->whereNull('late_notified_at')->whereRaw('COALESCE(is_started, 0) = 0')->update(['late_notified_at' => $now]);
            if (!$claimed) {
                continue;
            }

            $deadline = $this->deadlineFor($tc)->format('g:i A');
            $facility = $tc->encoded?->facility?->facilityname;

            $this->notifier->notify((int) $tc->doctor_id, 'late', 'Teleconsultation not started', $tc->title . ($facility ? ' · ' . $facility : '') . ', due ' . $due . '. Start it now, or use Can\'t start. It is cancelled automatically at ' . $deadline . '.', '/homes?tab=start', ['meet_id' => $tc->id]);
            if ($toRequester) {
                $this->notifier->notify((int) $tc->user_id, 'late', 'Physician has not started yet', $tc->title . ' with ' . $doctorName . ' was due at ' . $due . '. They have been reminded. If it does not start by ' . $deadline . ', it is cancelled and you can request another time.', '/homes?tab=join', ['meet_id' => $tc->id]);
            }
            $sent++;
        }

        return $sent;
    }

    /**
     * The physician's other teleconsult in progress (started, not ended, begun
     * within BUSY_WINDOW_HOURS), or null. Older unended calls are treated as
     * abandoned (browser closed without End), not as the physician being busy.
     * A paused call (physician stepped away) does not count; a resumed one counts
     * from when it resumed.
     */
    public function callInProgress(int $doctorId, ?int $exceptId = null): ?Teleconsult
    {
        // On either side of the call: a physician referring their own patient is busy too
        return Teleconsult::where(fn ($q) => $q->where('doctor_id', $doctorId)->orWhere('user_id', $doctorId))
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->whereRaw('COALESCE(is_started, 0) = 1')
            ->whereRaw('COALESCE(is_finished, 0) = 0')
            ->whereNull('paused_at')
            ->whereRaw('COALESCE(resumed_at, start_time) >= ?', [Carbon::now()->subHours(self::BUSY_WINDOW_HOURS)])
            ->first();
    }

    /**
     * When a not started teleconsult is cancelled as missed: MISSED_HOURS after
     * its time, or after the end of the physician's last call that ran past its
     * time (an overrunning call delays it, so the 2 hours restart from there).
     * While a call is in progress it is not cancelled at all (closeMissed).
     */
    public function deadlineFor(Teleconsult $tc): Carbon
    {
        $start = $tc->startsAt();
        $lastEnd = Teleconsult::where(fn ($q) => $q->where('doctor_id', $tc->doctor_id)->orWhere('user_id', $tc->doctor_id))
            ->where('id', '!=', $tc->id)
            ->where('finish_time', '>', $start)
            ->max('finish_time');

        return ($lastEnd ? Carbon::parse($lastEnd)->max($start) : $start)->copy()->addHours(self::MISSED_HOURS);
    }

    /** Cancel teleconsults not started MISSED_HOURS after their time. Returns how many. */
    public function closeMissed(?int $doctorId = null, ?int $requesterId = null): int
    {
        $now = Carbon::now();

        $missed = $this->notStarted($doctorId, $requesterId)
            ->whereRaw('TIMESTAMP(DATE(date_meeting), from_time) <= ?', [$now->copy()->subHours(self::MISSED_HOURS)])
            ->whereRaw('TIMESTAMP(DATE(date_meeting), from_time) > ?', [$now->copy()->subHours(self::CLOSE_WITHIN_HOURS)])
            ->get();

        $closed = 0;
        foreach ($missed as $tc) {
            // The physician is in (or just finished) a call that ran over: wait
            if ($this->callInProgress((int) $tc->doctor_id, (int) $tc->id) || $this->deadlineFor($tc)->gt($now)) {
                continue;
            }

            $claimed = DB::transaction(function () use ($tc, $now) {
                $claimed = Teleconsult::whereKey($tc->id)
                    ->whereRaw('COALESCE(is_started, 0) = 0')
                    ->whereRaw('COALESCE(is_finished, 0) = 0')
                    ->update(['cancelled_at' => $now, 'cancelled_by' => null, 'cancel_reason' => self::MISSED_REMARK, 'outcome' => 'missed']);
                if ($claimed) {
                    PendingMeeting::where('meet_id', $tc->id)->where('status', 'Accept')
                        ->update(['status' => 'Declined', 'remarks' => self::MISSED_REMARK]);
                }

                return $claimed;
            });
            if (!$claimed) {
                continue;
            }
            $closed++;

            // Old ones (e.g. the first run after deploying) close quietly
            if ($tc->startsAt()->lt($now->copy()->subHours(self::NOTIFY_WITHIN_HOURS))) {
                continue;
            }

            $when = $this->when($tc);
            $facility = $tc->encoded?->facility?->facilityname;
            $this->notifier->notify((int) $tc->doctor_id, 'cancelled', 'Missed teleconsultation cancelled', $tc->title . ($facility ? ' · ' . $facility : '') . ' (' . $when . ') was not started in time. The requester was asked to request another time.', '/homes?tab=start', ['meet_id' => $tc->id]);
            if ((int) $tc->user_id !== (int) $tc->doctor_id) {
                $this->notifier->notify((int) $tc->user_id, 'cancelled', 'Teleconsultation cancelled: not started', ucfirst($this->doctorName($tc)) . ' did not start ' . $tc->title . ' (' . $when . '). Please request another time.', '/homes?tab=requests', ['meet_id' => $tc->id]);
            }
        }

        return $closed;
    }

    /**
     * Finish calls that were started but never ended (browser closed without
     * End): BUSY_WINDOW_HOURS after they started (the same point from which
     * they stop counting as "physician busy"), and not before an hour past
     * their scheduled end. Forms become read-only, as after End. finish_time
     * stays null (the real end is unknown), so these never push back another
     * consult's missed deadline. Only calls started in the last
     * CLOSE_WITHIN_HOURS; older ones are history and left as they are.
     */
    public function closeAbandoned(?int $doctorId = null, ?int $requesterId = null): int
    {
        $now = Carbon::now();

        $stale = Teleconsult::with(self::RELATIONS)
            ->whereRaw('COALESCE(is_started, 0) = 1')
            ->whereRaw('COALESCE(is_finished, 0) = 0')
            // Paused calls close at the end of their day instead (closePaused)
            ->whereNull('paused_at')
            ->whereRaw('COALESCE(resumed_at, start_time) <= ?', [$now->copy()->subHours(self::BUSY_WINDOW_HOURS)])
            ->where('start_time', '>', $now->copy()->subHours(self::CLOSE_WITHIN_HOURS))
            // Both given: either side
            ->where(fn ($q) => $q->when($doctorId, fn ($q) => $q->where('doctor_id', $doctorId))
                ->when($requesterId, fn ($q) => $q->orWhere('user_id', $requesterId)))
            ->get();

        $closed = 0;
        foreach ($stale as $tc) {
            $end = $this->endsAt($tc);
            if ($end && $end->copy()->addHour()->gt($now)) {
                continue;
            }

            // Conditional: an End pressed at the same moment wins
            $claimed = Teleconsult::whereKey($tc->id)->whereRaw('COALESCE(is_finished, 0) = 0')
                ->update(['is_finished' => 1, 'auto_closed_at' => $now, 'outcome' => 'auto_closed']);
            if (!$claimed) {
                continue;
            }
            $closed++;

            $started = Carbon::parse($tc->start_time);
            if ($started->lt($now->copy()->subHours(self::NOTIFY_WITHIN_HOURS))) {
                continue;
            }
            $body = $tc->title . ' was started at ' . $started->format('M j, g:i A') . ' but never ended, so it was closed. Its forms are now read-only.';
            foreach (array_unique([(int) $tc->doctor_id, (int) $tc->user_id]) as $userId) {
                $this->notifier->notify($userId, 'finished', 'Teleconsultation closed automatically', $body, '/homes', ['meet_id' => $tc->id]);
            }
        }

        return $closed;
    }

    /**
     * The physician leaves a started call: for now (paused, meaning to come back
     * today), or to continue another day (back to their Pending queue to
     * re-confirm a time, as Can't start does; the forms are kept). The requester
     * is told why.
     *
     * @return array{outcome: 'paused'|'on_hold', teleconsult: Teleconsult}
     */
    public function leave(int $id, User $by, string $reason, bool $continueLater): array
    {
        // The messages add their own full stop
        $reason = rtrim(trim($reason), ' .');

        $tc = DB::transaction(function () use ($id, $by, $reason, $continueLater) {
            $tc = $this->lockedForPhysician($id, $by, 'Only the physician can leave a teleconsultation for later.');
            if (!(int) $tc->is_started) {
                abort(409, 'This teleconsultation has not started. Use Can\'t start instead.');
            }

            if ($continueLater) {
                // Not started again: it starts afresh at the re-confirmed time
                $tc->update([
                    'on_hold' => 1,
                    'is_started' => 0,
                    'start_time' => null,
                    'joined_at' => null,
                    'waiting_notified_at' => null,
                    'paused_at' => null,
                    'pause_reason' => null,
                    'resumed_at' => null,
                    'reminded_at' => null,
                    'late_notified_at' => null,
                    'busy_notified_at' => null,
                ]);
                $this->backToPending($tc, $by, self::LEFT_PREFIX . $reason);
            } else {
                $tc->update(['paused_at' => now(), 'pause_reason' => mb_substr($reason, 0, 255)]);
            }

            return $tc;
        });

        $tc->load(self::RELATIONS);
        if ((int) $tc->user_id !== (int) $tc->doctor_id) {
            $doctorName = ucfirst($this->doctorName($tc));
            if ($continueLater) {
                $this->notifier->notify((int) $tc->user_id, 'reconfirm', 'Teleconsultation to continue another day', $doctorName . ' had to leave ' . $tc->title . ': ' . $reason . '. They will confirm a new time. What was written in its forms is kept.', '/homes?tab=requests', ['meet_id' => $tc->id]);
            } else {
                $this->notifier->notify((int) $tc->user_id, 'paused', 'Physician stepped away', $doctorName . ' had to step away from ' . $tc->title . ': ' . $reason . '. You will be notified when they return. If they do not return today, the teleconsultation is closed.', '/homes?tab=join', ['meet_id' => $tc->id]);
            }
        }

        return ['outcome' => $continueLater ? 'on_hold' : 'paused', 'teleconsult' => $tc];
    }

    /** The physician is back in a paused call. True if it was paused. */
    public function resume(Teleconsult $tc): bool
    {
        $fields = ['paused_at' => null, 'pause_reason' => null, 'resumed_at' => now()];
        if (!$tc->joined_at) {
            // Waiting for the requester again: they are reminded again
            $fields['waiting_notified_at'] = null;
        }

        return (bool) Teleconsult::whereKey($tc->id)->whereNotNull('paused_at')
            ->whereRaw('COALESCE(is_finished, 0) = 0')
            ->update($fields);
    }

    /**
     * "Requester didn't join": the physician closes a call the requester never
     * entered, NO_SHOW_MINUTES after it started (or resumed). The physician can
     * still write their notes (NOTES_AFTER); the requester may request again.
     */
    public function markNoShow(int $id, User $by): Teleconsult
    {
        $tc = DB::transaction(function () use ($id, $by) {
            $tc = $this->lockedForPhysician($id, $by, 'Only the physician can close a teleconsultation as not attended.');
            if (!(int) $tc->is_started) {
                abort(409, 'This teleconsultation has not started.');
            }
            if ($tc->joined_at) {
                abort(409, 'The requester joined this teleconsultation. End it from the call instead.');
            }
            $allowedAt = $this->waitingSince($tc)->addMinutes(self::NO_SHOW_MINUTES);
            if ($allowedAt->gt(Carbon::now())) {
                abort(409, 'Please wait for the requester until ' . $allowedAt->format('g:i A') . '.');
            }
            $this->closeAsNoShow($tc);

            return $tc;
        });

        $tc->load(self::RELATIONS);
        $this->notifyNoShow($tc, false);

        return $tc;
    }

    /** Remind requesters the physician is waiting in the call. Returns how many. */
    public function nudgeWaiting(?int $doctorId = null, ?int $requesterId = null): int
    {
        $now = Carbon::now();
        $waiting = $this->waitingForRequester($doctorId, $requesterId)
            ->whereNull('waiting_notified_at')
            ->whereRaw('COALESCE(resumed_at, start_time) <= ?', [$now->copy()->subMinutes(self::WAITING_NUDGE_MINUTES)])
            ->whereRaw('COALESCE(resumed_at, start_time) > ?', [$now->copy()->subMinutes(self::NO_SHOW_AUTO_MINUTES)])
            ->get();

        $sent = 0;
        foreach ($waiting as $tc) {
            // Claim first, so overlapping runs never send twice
            $claimed = Teleconsult::whereKey($tc->id)->whereNull('waiting_notified_at')->whereNull('joined_at')->whereNull('paused_at')
                ->update(['waiting_notified_at' => $now]);
            if (!$claimed) {
                continue;
            }
            $since = $this->waitingSince($tc);
            $this->notifier->notify((int) $tc->user_id, 'waiting', 'The physician is waiting for you', ucfirst($this->doctorName($tc)) . ' started ' . $tc->title . ' at ' . $since->format('g:i A') . ' and is waiting in the call. Join now. If you have not joined by ' . $since->copy()->addMinutes(self::NO_SHOW_AUTO_MINUTES)->format('g:i A') . ', it is closed and you can request another time.', '/homes?tab=join', ['meet_id' => $tc->id]);
            $sent++;
        }

        return $sent;
    }

    /** Close calls the requester never joined, NO_SHOW_AUTO_MINUTES after they started. */
    public function closeNoShows(?int $doctorId = null, ?int $requesterId = null): int
    {
        $now = Carbon::now();
        $rows = $this->waitingForRequester($doctorId, $requesterId)
            ->whereRaw('COALESCE(resumed_at, start_time) <= ?', [$now->copy()->subMinutes(self::NO_SHOW_AUTO_MINUTES)])
            ->get();

        $closed = 0;
        foreach ($rows as $tc) {
            if (!DB::transaction(fn () => $this->closeAsNoShow($tc))) {
                continue;
            }
            $closed++;
            if ($this->waitingSince($tc)->gt($now->copy()->subHours(self::NOTIFY_WITHIN_HOURS))) {
                $this->notifyNoShow($tc, true);
            }
        }

        return $closed;
    }

    /**
     * Close calls paused (physician stepped away) and not resumed by the end of
     * that day, as interrupted. finish_time is when it was paused.
     */
    public function closePaused(?int $doctorId = null, ?int $requesterId = null): int
    {
        $now = Carbon::now();
        $rows = Teleconsult::with(self::RELATIONS)
            ->whereNotNull('paused_at')
            ->whereRaw('COALESCE(is_finished, 0) = 0')
            ->where('paused_at', '<', Carbon::today())
            // Both given: either side
            ->where(fn ($q) => $q->when($doctorId, fn ($q) => $q->where('doctor_id', $doctorId))
                ->when($requesterId, fn ($q) => $q->orWhere('user_id', $requesterId)))
            ->get();

        $closed = 0;
        foreach ($rows as $tc) {
            $claimed = DB::transaction(function () use ($tc) {
                // Conditional: a Resume or End at the same moment wins
                $claimed = Teleconsult::whereKey($tc->id)->whereNotNull('paused_at')
                    ->whereRaw('COALESCE(is_finished, 0) = 0')
                    ->update(['is_finished' => 1, 'finish_time' => DB::raw('paused_at'), 'outcome' => 'interrupted']);
                if ($claimed) {
                    PendingMeeting::where('meet_id', $tc->id)->where('status', 'Accept')
                        ->update(['status' => 'Declined', 'remarks' => self::INTERRUPTED_REMARK]);
                }

                return $claimed;
            });
            if (!$claimed) {
                continue;
            }
            $closed++;

            $paused = Carbon::parse($tc->paused_at);
            if ($paused->lt($now->copy()->subHours(self::NOTIFY_WITHIN_HOURS))) {
                continue;
            }
            $body = $tc->title . ' was paused at ' . $paused->format('M j, g:i A') . ' and not resumed that day, so it was closed.';
            $this->notifier->notify((int) $tc->doctor_id, 'finished', 'Teleconsultation closed: interrupted', $body, '/homes', ['meet_id' => $tc->id]);
            if ((int) $tc->user_id !== (int) $tc->doctor_id) {
                $this->notifier->notify((int) $tc->user_id, 'finished', 'Teleconsultation closed: interrupted', $body . ' Please request another time.', '/homes?tab=requests', ['meet_id' => $tc->id]);
            }
        }

        return $closed;
    }

    /** Started, not ended, not paused, the requester not in it yet (and not the physician themselves). */
    private function waitingForRequester(?int $doctorId, ?int $requesterId)
    {
        return Teleconsult::with(self::RELATIONS)
            ->whereRaw('COALESCE(is_started, 0) = 1')
            ->whereRaw('COALESCE(is_finished, 0) = 0')
            ->whereNull('joined_at')
            ->whereNull('paused_at')
            ->whereColumn('user_id', '!=', 'doctor_id')
            ->where('start_time', '>', Carbon::now()->subHours(self::CLOSE_WITHIN_HOURS))
            // Both given: either side
            ->where(fn ($q) => $q->when($doctorId, fn ($q) => $q->where('doctor_id', $doctorId))
                ->when($requesterId, fn ($q) => $q->orWhere('user_id', $requesterId)));
    }

    /** Call inside a transaction. False if the requester joined (or it ended) meanwhile. */
    private function closeAsNoShow(Teleconsult $tc): bool
    {
        $closed = Teleconsult::whereKey($tc->id)
            ->whereRaw('COALESCE(is_started, 0) = 1')
            ->whereRaw('COALESCE(is_finished, 0) = 0')
            ->whereNull('joined_at')
            ->update(['is_finished' => 1, 'finish_time' => Carbon::now(), 'outcome' => 'no_show', 'paused_at' => null, 'pause_reason' => null]);
        if ($closed) {
            PendingMeeting::where('meet_id', $tc->id)->where('status', 'Accept')
                ->update(['status' => 'Declined', 'remarks' => self::NO_SHOW_REMARK]);
        }

        return (bool) $closed;
    }

    private function notifyNoShow(Teleconsult $tc, bool $automatic): void
    {
        if ((int) $tc->user_id !== (int) $tc->doctor_id) {
            $this->notifier->notify((int) $tc->user_id, 'cancelled', 'Teleconsultation closed: you did not join', ucfirst($this->doctorName($tc)) . ' waited for you in ' . $tc->title . ' (' . $this->when($tc) . ') but you did not join, so it was closed. Please request another time.', '/homes?tab=requests', ['meet_id' => $tc->id]);
        }
        if ($automatic) {
            $facility = $tc->encoded?->facility?->facilityname;
            $this->notifier->notify((int) $tc->doctor_id, 'finished', 'Closed: the requester did not join', $tc->title . ($facility ? ' · ' . $facility : '') . ' was closed after ' . self::NO_SHOW_AUTO_MINUTES . ' minutes without the requester. You can still write your notes in its forms.', '/homes?tab=start', ['meet_id' => $tc->id]);
        }
    }

    /** When the physician began waiting for the requester: the start, or the last resume. */
    private function waitingSince(Teleconsult $tc): Carbon
    {
        return Carbon::parse($tc->resumed_at ?? $tc->start_time);
    }

    /** Lock the physician and their teleconsult for a change only they may make while it is open. */
    private function lockedForPhysician(int $id, User $by, string $notPhysician): Teleconsult
    {
        $peek = Teleconsult::withoutGlobalScopes()->find($id);
        if (!$peek || !in_array((int) $by->id, [(int) $peek->doctor_id, (int) $peek->user_id], true)) {
            abort(404, 'Teleconsultation not found.');
        }
        if ((int) $by->id !== (int) $peek->doctor_id) {
            abort(403, $notPhysician);
        }

        // Same per-physician lock as booking, accepting, cancelling and days off
        User::whereKey($peek->doctor_id)->lockForUpdate()->first();
        $tc = Teleconsult::withoutGlobalScopes()->lockForUpdate()->find($id);

        if ($tc->isCancelled()) {
            abort(409, 'This teleconsultation was cancelled.');
        }
        if ((int) $tc->on_hold) {
            abort(409, 'This teleconsultation is waiting for you to choose another time, under Pending.');
        }
        if ((int) $tc->is_finished) {
            abort(409, 'This teleconsultation has already ended.');
        }

        return $tc;
    }

    /** The scheduled end; past midnight when to_time is earlier than from_time. */
    private function endsAt(Teleconsult $tc): ?Carbon
    {
        if (!$tc->to_time || !$tc->from_time) {
            return null;
        }
        $end = Carbon::parse(Carbon::parse($tc->date_meeting)->toDateString() . ' ' . $tc->to_time);

        return $end->lt($tc->startsAt()) ? $end->addDay() : $end;
    }

    /** Accepted (not on hold, not cancelled: global scopes), not started, not finished. */
    private function notStarted(?int $doctorId, ?int $requesterId)
    {
        return Teleconsult::with(self::RELATIONS)
            ->whereRaw('COALESCE(is_started, 0) = 0')
            ->whereRaw('COALESCE(is_finished, 0) = 0')
            ->whereNotNull('from_time')
            ->whereDate('date_meeting', '<=', Carbon::today())
            // Both given: either side
            ->where(fn ($q) => $q->when($doctorId, fn ($q) => $q->where('doctor_id', $doctorId))
                ->when($requesterId, fn ($q) => $q->orWhere('user_id', $requesterId)));
    }

    private function doctorName(Teleconsult $tc): string
    {
        return $tc->doctor ? trim('Dr. ' . $tc->doctor->fname . ' ' . $tc->doctor->lname) : 'the physician';
    }

    private function when(Teleconsult $tc): string
    {
        return $tc->startsAt()->format('M j, g:i A');
    }
}
