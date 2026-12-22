<?php

namespace App\Services;

use App\Models\Teleconsult;

/**
 * Lets the two participants of a teleconsult into its video call.
 *
 * The signaling server (signaling-server/server.js) has no database, so it cannot
 * tell who belongs in a call. The API checks that, then hands out a short-lived
 * signed token naming the consult; the signaling server only checks the signature
 * (same REALTIME_SECRET) and puts the socket in that consult's room.
 *
 * It also hands out the TURN relay settings, so its password is not in the
 * JavaScript every visitor downloads.
 */
class CallAccessService
{
    /** Checked when joining only: a running call is not cut off when it expires. */
    public const TOKEN_MINUTES = 120;

    /** base64url("callId.userId.expires") . "." . hmac, or null when realtime is not set up. */
    public function tokenFor(Teleconsult $consult, int $userId): ?string
    {
        $secret = config('services.realtime.secret');
        if (!$secret) {
            return null;
        }

        $payload = rtrim(strtr(base64_encode(implode('.', [
            $consult->id,
            $userId,
            now()->addMinutes(self::TOKEN_MINUTES)->getTimestamp(),
        ])), '+/', '-_'), '=');

        // "call:" keeps these signatures apart from the notification rooms, which use the same secret
        return $payload . '.' . hash_hmac('sha256', 'call:' . $payload, $secret);
    }

    /**
     * STUN, plus the TURN relay when configured. With TURN_SECRET (coturn's
     * static-auth-secret) each user gets a login that expires; otherwise the fixed
     * TURN_USERNAME / TURN_CREDENTIAL are used.
     */
    public function iceServers(int $userId): array
    {
        $servers = [['urls' => 'stun:stun.l.google.com:19302']];
        $turn = config('services.turn');
        if (empty($turn['url'])) {
            return $servers;
        }

        if (!empty($turn['secret'])) {
            // Long enough for a call that runs over: coturn re-checks it during the call
            $username = now()->addHours(12)->getTimestamp() . ':' . $userId;
            $credential = base64_encode(hash_hmac('sha1', $username, $turn['secret'], true));
        } else {
            $username = $turn['username'] ?? null;
            $credential = $turn['credential'] ?? null;
        }

        if ($username && $credential) {
            $servers[] = ['urls' => $turn['url'], 'username' => $username, 'credential' => $credential];
        }

        return $servers;
    }
}
