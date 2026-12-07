<?php

namespace App\Http\Controllers\Notification;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use App\Models\UserNotification;
use App\Services\NotificationService;
use Illuminate\Http\Request;

/**
 * The signed-in user's notifications: device registration for Firebase push,
 * and the history behind the bell (list, read, delete).
 */
class UserNotificationController extends Controller
{
    /** Register (or refresh) this device's FCM token for the signed-in user. */
    public function registerToken(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:512'],
            'platform' => ['nullable', 'in:web,android'],
        ]);
        $hash = hash('sha256', $data['token']);

        // A device that changes hands (logout, another user logs in) moves to the new user
        DeviceToken::updateOrCreate(
            ['token_hash' => $hash],
            [
                'user_id' => $request->user()->id,
                'token' => $data['token'],
                'platform' => $data['platform'] ?? 'web',
                'last_seen_at' => now(),
            ],
        );

        return response()->json(['message' => 'Device registered.']);
    }

    /** Stop pushing to this device (on logout). */
    public function unregisterToken(Request $request)
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:512']]);
        DeviceToken::where('token_hash', hash('sha256', $data['token']))
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json(['message' => 'Device removed.']);
    }

    /** Latest notifications (newest first) and the unread count. */
    public function index(Request $request)
    {
        $userId = $request->user()->id;
        $limit = min(max((int) $request->query('limit', 30), 1), 100);

        return response()->json([
            // socket.io room for live "check now" signals (null when realtime is off)
            'channel' => NotificationService::channelFor($userId),
            'notifications' => UserNotification::where('user_id', $userId)
                ->latest('id')
                ->limit($limit)
                ->get(['id', 'type', 'title', 'body', 'link', 'read_at', 'created_at']),
            'unread' => UserNotification::where('user_id', $userId)->whereNull('read_at')->count(),
        ]);
    }

    /** Mark some notifications read (ids) or unread (ids + unread=1). */
    public function markRead(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:200'],
            'ids.*' => ['integer'],
            'unread' => ['nullable', 'boolean'],
        ]);
        UserNotification::where('user_id', $request->user()->id)
            ->whereIn('id', $data['ids'])
            ->update(['read_at' => $request->boolean('unread') ? null : now()]);

        return response()->json(['message' => 'Updated.']);
    }

    public function markAllRead(Request $request)
    {
        UserNotification::where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['message' => 'All read.']);
    }

    public function destroy(Request $request, int $id)
    {
        UserNotification::where('user_id', $request->user()->id)->whereKey($id)->delete();

        return response()->json(['message' => 'Removed.']);
    }
}
