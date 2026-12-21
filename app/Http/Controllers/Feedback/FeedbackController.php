<?php

namespace App\Http\Controllers\Feedback;

use App\Http\Controllers\Controller;
use App\Models\Feedback;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

/**
 * App feedback: any signed-in user reports a problem, suggests an improvement or asks
 * a question; reviewers (REVIEWER_LEVELS) read everyone's, set a status and reply.
 *
 * Uses the legacy `feedback` table as it is:
 * - `action`  holds the status: null = new, 'in_review', 'resolved'
 * - `remarks` holds the reviewer's reply (varchar 255)
 * - `void`    1 hides an entry (soft delete)
 * - `tel_no`  is an unsigned int, too small for an 11-digit mobile number, so it is
 *             not collected (always 0); reviewers see the sender's account contact.
 * - The text columns are latin1, which has no emoji, ₱ or ✅. Saving one of those
 *   fails, so the save is retried with them left out (see saveText). Emoji are not
 *   needed in feedback, so the table stays latin1 by choice.
 */
class FeedbackController extends Controller
{
    // Keep in sync with FEEDBACK_REVIEWER_LEVELS in the frontend's src/utils/roles.ts
    private const REVIEWER_LEVELS = ['superadmin', 'admin'];

    private const STATUSES = ['new', 'in_review', 'resolved'];

    public function __construct(private NotificationService $notifications) {}

    /** Reviewers get everyone's feedback; everyone else gets their own. */
    public function index(Request $request)
    {
        $user = $request->user();
        $reviewer = $this->isReviewer($user);

        $rows = Feedback::query()
            ->where('void', 0)
            ->when(!$reviewer, fn ($q) => $q->where('user_id', $user->id))
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        $senders = $reviewer
            ? User::with('facility:id,facilityname')
                ->whereIn('id', $rows->pluck('user_id')->unique())
                ->get(['id', 'fname', 'mname', 'lname', 'level', 'contact', 'email', 'facility_id'])
                ->keyBy('id')
            : collect();

        return response()->json([
            'is_reviewer' => $reviewer,
            'feedback' => $rows->map(fn (Feedback $f) => $this->present($f, $user->id, $senders->get($f->user_id))),
        ]);
    }

    /** Reviewers' menu badge: how many are still new. */
    public function summary(Request $request)
    {
        abort_unless($this->isReviewer($request->user()), 403);

        return response()->json([
            'new' => Feedback::where('void', 0)->whereNull('action')->count(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
        ]);

        $feedback = $this->saveText(fn (bool $safe) => Feedback::create([
            'user_id' => $request->user()->id,
            'subject' => $this->text($data['subject'], $safe),
            'message' => $this->text($data['message'], $safe),
            'tel_no' => 0,
            'void' => 0,
        ]));

        return response()->json(['feedback' => $this->present($feedback, $request->user()->id)], 201);
    }

    /** Reviewers set the status and reply; the sender is notified of a change. */
    public function update(Request $request, int $id)
    {
        abort_unless($this->isReviewer($request->user()), 403, 'Only admins can respond to feedback.');

        $feedback = Feedback::where('void', 0)->findOrFail($id);

        $data = $request->validate([
            'status' => ['required', 'in:' . implode(',', self::STATUSES)],
            'remarks' => ['nullable', 'string', 'max:255'],
        ]);

        $status = $data['status'] === 'new' ? null : $data['status'];

        // Only a request that sends remarks changes them; a status-only update keeps the reply
        $remarksSent = $request->exists('remarks');
        $remarks = $remarksSent
            ? (trim((string) ($data['remarks'] ?? '')) !== '' ? trim($data['remarks']) : null)
            : $feedback->remarks;

        $statusChanged = $feedback->action !== $status;
        $remarksChanged = $feedback->remarks !== $remarks;

        $this->saveText(fn (bool $safe) => $feedback->update([
            'action' => $status,
            'remarks' => $remarks === null ? null : $this->text($remarks, $safe),
        ]));
        $remarks = $feedback->remarks; // as stored, for the notification

        // Tell the sender, unless reviewers are answering their own feedback
        if (($statusChanged || $remarksChanged) && (int) $feedback->user_id !== (int) $request->user()->id) {
            $title = $status === 'resolved'
                ? 'Your feedback was resolved'
                : 'Your feedback was updated';

            $this->notifications->notify(
                (int) $feedback->user_id,
                'feedback',
                $title,
                $remarks ? "\"{$feedback->subject}\": {$remarks}" : "\"{$feedback->subject}\"",
                '/feedback',
            );
        }

        return response()->json(['feedback' => $this->present($feedback->fresh(), $request->user()->id)]);
    }

    /** Senders can withdraw their own until it is reviewed; reviewers can remove any. */
    public function destroy(Request $request, int $id)
    {
        $user = $request->user();
        $feedback = Feedback::where('void', 0)->findOrFail($id);

        $ownAndNew = (int) $feedback->user_id === (int) $user->id && $feedback->action === null;
        abort_unless($ownAndNew || $this->isReviewer($user), 403, 'This feedback can no longer be withdrawn.');

        $feedback->update(['void' => 1]);

        return response()->noContent();
    }

    /**
     * Runs a save; if MySQL rejects a character the latin1 columns cannot hold
     * (error 1366: emoji, ₱, ✅ ...), runs it again with those characters left out.
     */
    private function saveText(callable $save)
    {
        try {
            return $save(false);
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1366) {
                throw $e;
            }

            return $save(true);
        }
    }

    /** Trimmed text; with $safe, characters outside Windows-1252 (MySQL latin1) are dropped. */
    private function text(string $value, bool $safe): string
    {
        if ($safe) {
            $value = str_replace("\u{20B1}", "PHP ", $value); // keep the meaning of amounts: '₱500' -> 'PHP 500'
            $previous = mb_substitute_character();
            mb_substitute_character('none');
            $value = mb_convert_encoding(mb_convert_encoding($value, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252');
            mb_substitute_character($previous);

            $value = preg_replace('/ {2,}/', ' ', $value); // "freezes 😡 now" -> "freezes now"
        }

        return trim($value);
    }

    private function isReviewer(?User $user): bool
    {
        return $user !== null && in_array($user->level, self::REVIEWER_LEVELS, true);
    }

    private function present(Feedback $f, int $viewerId, ?User $sender = null): array
    {
        return [
            'id' => $f->id,
            'subject' => $f->subject,
            'message' => $f->message,
            'status' => $f->action ?: 'new',
            'remarks' => $f->remarks,
            'created_at' => optional($f->created_at)->toIso8601String(),
            'updated_at' => optional($f->updated_at)->toIso8601String(),
            'is_mine' => (int) $f->user_id === $viewerId,
            'sender' => $sender ? [
                'name' => trim(preg_replace('/\s+/', ' ', "{$sender->fname} {$sender->mname} {$sender->lname}")),
                'level' => $sender->level,
                'facility' => $sender->facility?->facilityname,
                'contact' => $sender->contact,
                'email' => $sender->email,
            ] : null,
        ];
    }
}
