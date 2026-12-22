<?php

namespace App\Services;

use App\Models\PendingMeeting;
use App\Models\Teleconsult;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Closes Pending teleconsultation requests that can no longer be accepted:
 *
 * - Lost: the physician accepted another request at an overlapping time.
 * - Expired: no answer within REPLY_HOURS, or the requested time has passed.
 * - Re-confirmation expired: an accepted teleconsult put back on hold (day off,
 *   "Can't start") that the physician did not give a new time within
 *   RECONFIRM_HOURS. Its on-hold teleconsult is cancelled too.
 *
 * All are set to Declined with a remark the requester sees under My Requests,
 * and the requester is notified so they can request another time.
 */
class RequestOutcomeService
{
    /** Unanswered requests are declined after this long (counted from the last edit). */
    public const REPLY_HOURS = 2;

    /**
     * Re-confirmations get longer (counted from being put on hold): they follow
     * the physician's emergency or day off, and the original time is usually
     * already past, so "the time passed" does not close them.
     */
    public const RECONFIRM_HOURS = 24;

    /** Remarks of a request its requester withdrew (status Declined), before the reason. */
    public const WITHDRAWN_PREFIX = 'Withdrawn by the requester: ';

    public const RECONFIRM_EXPIRED_REMARK = 'The physician did not choose a new time within ' . self::RECONFIRM_HOURS . ' hours. Please request another time.';

    /** Requests that expired longer ago than this are closed without a notification. */
    private const NOTIFY_WITHIN_HOURS = 24;

    public const LOST_REMARK = 'The physician accepted another request for this time. Please request another time.';

    public const EXPIRED_REMARK = 'No reply from the physician within ' . self::REPLY_HOURS . ' hours. Please request another time.';

    public const PASSED_REMARK = 'The requested time passed without a reply. Please request another time.';

    public function __construct(private NotificationService $notifier) {}

    /**
     * Inside the accept transaction (the physician row is already locked):
     * decline this physician's other Pending requests overlapping the accepted
     * time. Returns them so the caller can notify after the commit.
     */
    public function declineOverlapping(PendingMeeting $accepted, string $date, string $from, string $to): Collection
    {
        $from = substr($from, 0, 5);
        $to = substr($to, 0, 5);

        $lost = PendingMeeting::where('doctor_id', $accepted->doctor_id)
            ->where('status', 'Pending')
            ->whereNull('meet_id')
            ->whereKeyNot($accepted->id)
            ->whereDate('sched_date', $date)
            ->lockForUpdate()
            ->get()
            ->filter(fn ($p) => $p->sched_from && $p->sched_to
                && substr($p->sched_from, 0, 5) < $to && $from < substr($p->sched_to, 0, 5))
            ->values();

        foreach ($lost as $p) {
            $p->update(['status' => 'Declined', 'remarks' => self::LOST_REMARK]);
        }

        return $lost;
    }

    /** After the commit: tell each requester their time went to another request. */
    public function notifyLost(Collection $lost, User $doctor): void
    {
        $doctorName = trim('Dr. ' . $doctor->fname . ' ' . $doctor->lname);
        foreach ($lost as $p) {
            $this->notifier->notify(
                (int) $p->user_id,
                'declined',
                'Requested time is no longer available',
                $doctorName . ' accepted another request for ' . $this->when($p) . '. Please choose another time.',
                '/homes?tab=requests',
                ['request_id' => $p->id],
            );
        }
    }

    /**
     * Decline unanswered requests (older than REPLY_HOURS, or whose time has
     * passed). Optionally only those of one physician or one requester.
     * Safe to run concurrently with accepts: each row is claimed with a
     * status check, so an accepted request is never declined.
     */
    public function expireStale(?int $doctorId = null, ?int $requesterId = null): int
    {
        $now = Carbon::now();
        $cutoff = $now->copy()->subHours(self::REPLY_HOURS);

        $candidates = PendingMeeting::with(['doctor:id,fname,lname', 'encoded:id,facility_id', 'encoded.facility:id,facilityname'])
            ->where('status', 'Pending')
            ->whereNull('meet_id')
            // Both given: either side
            ->where(fn ($q) => $q->when($doctorId, fn ($q, $v) => $q->where('doctor_id', $v))
                ->when($requesterId, fn ($q, $v) => $q->orWhere('user_id', $v)))
            ->where(function ($q) use ($cutoff, $now) {
                $q->where('updated_at', '<=', $cutoff)
                    ->orWhereDate('sched_date', '<', $now->toDateString())
                    ->orWhere(fn ($q) => $q->whereDate('sched_date', $now->toDateString())
                        ->where('sched_from', '<=', $now->format('H:i:s')));
            })
            ->get();

        $closed = 0;
        foreach ($candidates as $p) {
            $passed = $p->sched_date
                && Carbon::parse(Carbon::parse($p->sched_date)->toDateString() . ' ' . $p->sched_from)->lte($now);
            $remark = $passed ? self::PASSED_REMARK : self::EXPIRED_REMARK;

            // Claim it: does nothing if the physician answered in the meantime
            $changed = PendingMeeting::whereKey($p->id)
                ->where('status', 'Pending')
                ->whereNull('meet_id')
                ->update(['status' => 'Declined', 'remarks' => $remark]);
            if (!$changed) {
                continue;
            }
            $closed++;

            // Long-forgotten requests (e.g. the first run on old data) close quietly
            if (Carbon::parse($p->updated_at)->lt($now->copy()->subHours(self::NOTIFY_WITHIN_HOURS))) {
                continue;
            }

            $doctorName = $p->doctor ? trim('Dr. ' . $p->doctor->fname . ' ' . $p->doctor->lname) : 'The physician';
            $this->notifier->notify(
                (int) $p->user_id,
                'declined',
                $passed ? 'Requested time has passed' : 'Teleconsultation request expired',
                $doctorName . ' did not reply' . ($p->sched_date ? ' for ' . $this->when($p) : '') . '. Please choose another time.',
                '/homes?tab=requests',
                ['request_id' => $p->id],
            );

            // The physician too, so a request doesn't just vanish from their Pending list
            $requester = $p->encoded?->facility?->facilityname;
            $this->notifier->notify(
                (int) $p->doctor_id,
                'expired',
                $passed ? 'Request closed: requested time passed' : 'Request closed: no reply in ' . self::REPLY_HOURS . ' hours',
                trim(implode(' · ', array_filter([
                    $requester,
                    $p->sched_date ? $this->when($p) : null,
                    $p->title,
                ]))) . '. The requester was asked to choose another time.',
                '/homes?tab=pending',
                ['request_id' => $p->id],
            );
        }

        return $closed + $this->expireReconfirmations($doctorId, $requesterId);
    }

    /**
     * Close re-confirmations (an accepted teleconsult put back on hold by the
     * physician's day off or "Can't start") that the physician has not answered
     * within RECONFIRM_HOURS of putting it on hold: the request is declined,
     * the on-hold teleconsult cancelled, and both sides told. Each row is
     * claimed with a status check, so a re-confirmation accepted at the same
     * moment is never closed.
     */
    public function expireReconfirmations(?int $doctorId = null, ?int $requesterId = null): int
    {
        $now = Carbon::now();

        // updated_at is when it was put on hold (nothing else edits it while it waits)
        $candidates = PendingMeeting::with(['doctor:id,fname,lname', 'encoded:id,facility_id', 'encoded.facility:id,facilityname'])
            ->where('status', 'Pending')
            ->whereNotNull('meet_id')
            ->where('updated_at', '<=', $now->copy()->subHours(self::RECONFIRM_HOURS))
            // Both given: either side
            ->where(fn ($q) => $q->when($doctorId, fn ($q, $v) => $q->where('doctor_id', $v))
                ->when($requesterId, fn ($q, $v) => $q->orWhere('user_id', $v)))
            ->get();

        $closed = 0;
        foreach ($candidates as $p) {
            $changed = DB::transaction(function () use ($p, $now) {
                $changed = PendingMeeting::whereKey($p->id)
                    ->where('status', 'Pending')
                    ->whereNotNull('meet_id')
                    ->update(['status' => 'Declined', 'remarks' => self::RECONFIRM_EXPIRED_REMARK]);
                if ($changed) {
                    // notCancelled still applies: a consult already withdrawn stays as it is
                    Teleconsult::withoutGlobalScope('notOnHold')
                        ->whereKey($p->meet_id)
                        ->where('on_hold', 1)
                        ->update(['cancelled_at' => $now, 'cancelled_by' => null, 'cancel_reason' => self::RECONFIRM_EXPIRED_REMARK, 'outcome' => 'cancelled']);
                }

                return $changed;
            });
            if (!$changed) {
                continue;
            }
            $closed++;

            // Expired long ago (e.g. the first run on old data): close quietly
            if (Carbon::parse($p->updated_at)->lt($now->copy()->subHours(self::RECONFIRM_HOURS + self::NOTIFY_WITHIN_HOURS))) {
                continue;
            }

            $doctorName = $p->doctor ? trim('Dr. ' . $p->doctor->fname . ' ' . $p->doctor->lname) : 'The physician';
            $this->notifier->notify(
                (int) $p->user_id,
                'declined',
                'Re-confirmation expired',
                $doctorName . ' did not choose a new time for ' . $p->title . ' within ' . self::RECONFIRM_HOURS . ' hours. Please request another time.',
                '/homes?tab=requests',
                ['request_id' => $p->id, 'meet_id' => $p->meet_id],
            );
            $this->notifier->notify(
                (int) $p->doctor_id,
                'expired',
                'Re-confirmation closed: no reply in ' . self::RECONFIRM_HOURS . ' hours',
                trim(implode(' · ', array_filter([$p->encoded?->facility?->facilityname, $p->title]))) . '. The requester was asked to request another time.',
                '/homes?tab=pending',
                ['request_id' => $p->id, 'meet_id' => $p->meet_id],
            );
        }

        return $closed;
    }

    /**
     * The requester withdraws their own Pending request (not yet answered).
     * Re-confirmations (meet_id set) are withdrawn through the teleconsult's
     * cancel instead, since their on-hold teleconsult must be cancelled too.
     * Claimed with a status check, so an accept at the same moment wins or
     * loses cleanly. The physician is told (no chime: nothing for them to do).
     */
    public function withdraw(int $id, User $by, string $reason): PendingMeeting
    {
        $reason = rtrim(trim($reason), ' .');

        $p = PendingMeeting::with(['encoded:id,facility_id', 'encoded.facility:id,facilityname'])->find($id);
        if (!$p || (int) $p->user_id !== (int) $by->id) {
            abort(404, 'Request not found.');
        }
        if ($p->meet_id) {
            abort(409, 'This request was already accepted. Cancel it from Join, or withdraw it from My Requests if it is waiting to be re-confirmed.');
        }

        $changed = PendingMeeting::whereKey($p->id)
            ->where('status', 'Pending')
            ->whereNull('meet_id')
            ->update(['status' => 'Declined', 'remarks' => mb_substr(self::WITHDRAWN_PREFIX . $reason, 0, 255)]);
        if (!$changed) {
            $p->refresh();
            abort(409, $p->status === 'Accept'
                ? 'The physician has just accepted this request. Cancel it from Join if you no longer need it.'
                : 'This request was already closed.');
        }

        $this->notifier->notify(
            (int) $p->doctor_id,
            'withdrawn',
            'Request withdrawn',
            trim(implode(' · ', array_filter([
                $p->encoded?->facility?->facilityname,
                $p->sched_date ? $this->when($p) : null,
                $p->title,
            ]))) . '. Reason: ' . $reason . '.',
            '/homes?tab=pending',
            ['request_id' => $p->id],
        );

        return $p->refresh();
    }

    private function when(PendingMeeting $p): string
    {
        return Carbon::parse($p->sched_date)->format('M j') . ', ' . Carbon::parse($p->sched_from)->format('g:i A');
    }
}
