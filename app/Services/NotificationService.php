<?php

namespace App\Services;

use App\Models\DeviceToken;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends a notification to a user: saves it to their history (the bell) and
 * pushes it through Firebase to every device they registered.
 *
 * - Web browsers get a data-only message. The app shows it while open (and
 *   refreshes its lists); the service worker shows it when the tab is closed.
 * - The Android app gets a notification message, shown by the system tray.
 *
 * - Every open Telemed tab also gets a live "check now" signal through the socket.io
 *   server (no content, no browser permission needed), so the bell and the in-app
 *   toast update at once even where push is off.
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

        $this->signal($userId);
        $this->push($notification);

        return $notification;
    }

    /**
     * The user's private socket.io room: unguessable without the shared secret, so
     * nobody can listen for someone else's signals. Null when realtime is off.
     */
    public static function channelFor(int $userId): ?string
    {
        $secret = config('services.realtime.secret');

        return $secret ? hash_hmac('sha256', 'notifications:' . $userId, $secret) : null;
    }

    /** Tell the user's open tabs to fetch their notifications now. */
    private function signal(int $userId): void
    {
        $channel = self::channelFor($userId);
        if (!$channel) {
            return;
        }

        try {
            Http::connectTimeout(1)->timeout(2)
                ->withHeaders(['X-Realtime-Secret' => config('services.realtime.secret')])
                ->post(rtrim(config('services.realtime.url'), '/') . '/internal/notify', ['room' => $channel]);
        } catch (\Throwable $e) {
            // Socket server down: tabs still find it on their next check
            Log::info('Realtime signal failed: ' . $e->getMessage());
        }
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
