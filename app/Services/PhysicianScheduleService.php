<?php

namespace App\Services;

use App\Models\PendingMeeting;
use App\Models\PhysicianAvailability;
use App\Models\PhysicianDayOff;
use App\Models\Teleconsult;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

/**
 * Turns a physician's weekly hours into bookable slots.
 *
 * A slot is free when it is inside the physician's hours for that weekday, the
 * date is not a day off, it starts at least LEAD_MINUTES from now, and it does
 * not overlap a scheduled teleconsult.
 *
 * Pending requests do not hold their slot: several facilities may request the
 * same time, and the slot is taken only when the physician accepts one of them
 * (the others are then declined, see RequestOutcomeService). Each slot reports
 * how many Pending requests it already has.
 */
class PhysicianScheduleService
{
    /**
     * How soon a slot can be requested, counted from now: anything that has not
     * started yet, with a small buffer (at 9:48 the 10:00 slot is still bookable).
     * The physician still has to accept it.
     */
    public const LEAD_MINUTES = 5;

    /** How far ahead requesters can book (about three months, so next month's slots are always open). */
    public const HORIZON_DAYS = 90;

    public const SLOT_LENGTHS = [15, 30, 45, 60];

    /** Receiving physicians: doctors whose category is not the referring-RHU one. */
    public static function physicianQuery()
    {
        return \App\Models\User::query()
            ->where('level', 'doctor')
            ->whereHas('doccat', fn ($q) => $q->where('category_name', '!=', Teleconsult::RHU_CATEGORY));
    }

    /**
     * Slots for one physician on one date.
     *
     * @return array<int, array{from: string, to: string, available: bool, reason: ?string, requests: int}>
     */
    public function slotsFor(int $doctorId, string $date, ?int $ignorePendingId = null): array
    {
        $ctx = $this->loadContext([$doctorId], $date, $date, $ignorePendingId);

        return $this->buildSlots($ctx, $doctorId, Carbon::parse($date));
    }

    /** The first free slot per physician within the booking horizon, keyed by physician id. */
    public function nextAvailableFor(array $doctorIds): array
    {
        if (!$doctorIds) {
            return [];
        }

        $start = Carbon::today();
        $end = Carbon::today()->addDays(self::HORIZON_DAYS);
        $ctx = $this->loadContext($doctorIds, $start->toDateString(), $end->toDateString());

        $result = [];
        foreach ($doctorIds as $id) {
            $result[$id] = null;
            if (!$ctx['blocks']->has($id)) {
                continue;
            }
            foreach (CarbonPeriod::create($start, $end) as $day) {
                $free = collect($this->buildSlots($ctx, $id, $day))->firstWhere('available', true);
                if ($free) {
                    $result[$id] = ['date' => $day->toDateString()] + $free;
                    break;
                }
            }
        }

        return $result;
    }

    /** Dates in the horizon on which the physician has at least one free slot. */
    public function availableDates(int $doctorId): array
    {
        $start = Carbon::today();
        $end = Carbon::today()->addDays(self::HORIZON_DAYS);
        $ctx = $this->loadContext([$doctorId], $start->toDateString(), $end->toDateString());

        $dates = [];
        foreach (CarbonPeriod::create($start, $end) as $day) {
            if (collect($this->buildSlots($ctx, $doctorId, $day))->contains('available', true)) {
                $dates[] = $day->toDateString();
            }
        }

        return $dates;
    }

    /** The free slot starting at $from on $date, or null if it is not bookable. */
    public function findFreeSlot(int $doctorId, string $date, string $from, ?int $ignorePendingId = null): ?array
    {
        $from = Carbon::parse($from)->format('H:i');

        return collect($this->slotsFor($doctorId, $date, $ignorePendingId))
            ->first(fn ($s) => $s['available'] && $s['from'] === $from);
    }

    /**
     * Why $from-$to on $date cannot be scheduled for the physician, or null if it can:
     * 'unavailable' (inside a day off / emergency) or 'booked' (overlaps a
     * scheduled teleconsult). Pending requests never block.
     */
    public function conflictFor(int $doctorId, string $date, string $from, string $to, ?int $ignorePendingId = null): ?string
    {
        $ctx = $this->loadContext([$doctorId], $date, $date, $ignorePendingId);
        $key = $doctorId . '|' . $date;
        [$f, $t] = [$this->toMinutes($from), $this->toMinutes($to)];

        if ($this->overlapsAny($f, $t, $ctx['daysOff']->get($key, collect()))) {
            return 'unavailable';
        }

        return $this->overlapsAny($f, $t, $ctx['busy']->get($key, collect())) ? 'booked' : null;
    }

    public function hasConflict(int $doctorId, string $date, string $from, string $to, ?int $ignorePendingId = null): bool
    {
        return $this->conflictFor($doctorId, $date, $from, $to, $ignorePendingId) !== null;
    }

    /**
     * Everything slot computation needs for some physicians and a date range, in four queries.
     * $ignorePendingId leaves that request out of the per-slot request counts.
     */
    private function loadContext(array $doctorIds, string $from, string $to, ?int $ignorePendingId = null): array
    {
        $blocks = PhysicianAvailability::whereIn('user_id', $doctorIds)
            ->orderBy('start_time')
            ->get()
            ->groupBy('user_id');

        // Unavailability per physician and date, as minute ranges (whole day = 0-1440)
        $daysOff = PhysicianDayOff::whereIn('user_id', $doctorIds)
            ->whereBetween('date', [$from, $to])
            ->get()
            ->map(fn ($d) => [
                'key' => $d->user_id . '|' . $d->date->toDateString(),
                'from' => $d->isWholeDay() ? 0 : $this->toMinutes($d->start_time),
                'to' => $d->isWholeDay() ? 24 * 60 : $this->toMinutes($d->end_time),
                'whole' => $d->isWholeDay(),
            ])
            ->groupBy('key');

        $consults = Teleconsult::whereIn('doctor_id', $doctorIds)
            ->whereBetween('date_meeting', [$from, $to])
            ->get(['doctor_id', 'date_meeting', 'from_time', 'to_time'])
            ->map(fn ($t) => [
                'key' => $t->doctor_id . '|' . Carbon::parse($t->date_meeting)->toDateString(),
                'from' => $this->toMinutes($t->from_time),
                'to' => $this->toMinutes($t->to_time),
            ]);

        // Requests waiting for an answer (re-confirmations excluded: their time is inside a day off)
        $requests = PendingMeeting::whereIn('doctor_id', $doctorIds)
            ->where('status', 'Pending')
            ->whereNull('meet_id')
            ->whereNotNull('sched_date')
            ->whereBetween('sched_date', [$from, $to])
            ->when($ignorePendingId, fn ($q) => $q->where('id', '!=', $ignorePendingId))
            ->get(['doctor_id', 'sched_date', 'sched_from', 'sched_to'])
            ->map(fn ($p) => [
                'key' => $p->doctor_id . '|' . Carbon::parse($p->sched_date)->toDateString(),
                'from' => $this->toMinutes($p->sched_from),
                'to' => $this->toMinutes($p->sched_to),
            ]);

        return [
            'blocks' => $blocks,
            'daysOff' => $daysOff,
            'busy' => $consults->groupBy('key'),
            'requests' => $requests->groupBy('key'),
        ];
    }

    private function buildSlots(array $ctx, int $doctorId, Carbon $day): array
    {
        $date = $day->toDateString();
        $off = $ctx['daysOff']->get($doctorId . '|' . $date, collect());

        // Nothing before today, past the booking horizon, or on a whole day off
        if ($day->lt(Carbon::today()) || $day->gt(Carbon::today()->addDays(self::HORIZON_DAYS)) || $off->contains('whole', true)) {
            return [];
        }

        $blocks = $ctx['blocks']->get($doctorId, collect())->where('day_of_week', $day->dayOfWeek);
        $busy = $ctx['busy']->get($doctorId . '|' . $date, collect());
        $requested = $ctx['requests']->get($doctorId . '|' . $date, collect());
        $earliest = Carbon::now()->addMinutes(self::LEAD_MINUTES);

        $slots = [];
        foreach ($blocks as $block) {
            $len = max(5, (int) $block->slot_minutes);
            $end = $this->toMinutes($block->end_time);
            for ($t = $this->toMinutes($block->start_time); $t + $len <= $end; $t += $len) {
                $reason = null;
                if ($day->copy()->startOfDay()->addMinutes($t)->lt($earliest)) {
                    $reason = 'past';
                } elseif ($this->overlapsAny($t, $t + $len, $off)) {
                    $reason = 'unavailable';
                } elseif ($this->overlapsAny($t, $t + $len, $busy)) {
                    $reason = 'booked';
                }
                $slots[] = [
                    'from' => $this->fromMinutes($t),
                    'to' => $this->fromMinutes($t + $len),
                    'available' => $reason === null,
                    'reason' => $reason,
                    'requests' => $requested->filter(fn ($r) => $t < $r['to'] && $r['from'] < $t + $len)->count(),
                ];
            }
        }

        return $slots;
    }

    private function overlapsAny(int $from, int $to, Collection $busy): bool
    {
        return $busy->contains(fn ($b) => $from < $b['to'] && $b['from'] < $to);
    }

    private function toMinutes(?string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', (string) $time) + [0, 0]);

        return $h * 60 + $m;
    }

    private function fromMinutes(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
