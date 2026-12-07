<?php

namespace App\Services;

use App\Models\DeviceToken;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Log;

/**
 * Sends a notification to a user: saves it to their history (the bell) and
 * pushes it through Firebase to every device they registered.
 *
 * - Web browsers get a data-only message. The app shows it while open (and
 *   refreshes its lists); the service worker shows it when the tab is closed.
 * - The Android app gets a notification message, shown by the system tray.
 *
 * Never throws: a failed push must not undo the action that caused it.
 */
class NotificationService
{
    public function __construct(private FcmClient $fcm) {}

    /**
     * @param string      $type  request, accepted, declined, reconfirm, unavailable, started, finished, reminder
     * @param string|null $link  in-app path opened when the notification is clicked, e.g. /homes?tab=pending
     */
    public function notify(int $userId, string $type, string $title, ?string $body = null, ?string $link = null, array $data = []): ?UserNotification
    {
        try {
            $notification = UserNotification::create([
                'user_id' => $userId,
                'type' => $type,
                'title' => mb_substr($title, 0, 255),
                'body' => $body !== null ? mb_substr($body, 0, 500) : null,
                'link' => $link,
                'data' => $data ?: null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Saving notification failed: ' . $e->getMessage());

            return null;
        }

        $this->push($notification);

        return $notification;
    }

    private function push(UserNotification $n): void
    {
        if (!$this->fcm->configured()) {
            return;
        }

        // FCM data values must be strings
        $data = array_map('strval', array_filter([
            'id' => $n->id,
            'type' => $n->type,
            'title' => $n->title,
            'body' => $n->body ?? '',
            'link' => $n->link ?? '/homes',
            'time' => $n->created_at?->toIso8601String(),
        ] + collect($n->data ?? [])->map(fn ($v) => is_scalar($v) ? $v : json_encode($v))->all(), fn ($v) => $v !== null));

        foreach (DeviceToken::where('user_id', $n->user_id)->get() as $device) {
            $message = $device->platform === 'android'
                ? [
                    'data' => $data,
                    'android' => [
                        'priority' => 'high',
                        'notification' => [
                            'title' => $n->title,
                            'body' => $n->body ?? '',
                            'channel_id' => 'teleconsult',
                            'tag' => 'tele-' . $n->id,
                        ],
                    ],
                ]
                : [
                    'data' => $data,
                    'webpush' => ['headers' => ['Urgency' => 'high', 'TTL' => '86400']],
                ];

            if ($this->fcm->send($device->token, $message) === 'invalid') {
                $device->delete();
            }
        }
    }
}
