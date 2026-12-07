<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Minimal Firebase Cloud Messaging (HTTP v1) client.
 *
 * Authenticates with the service account file (FIREBASE_CREDENTIALS, default
 * storage/app/firebase/service-account.json, never committed): a JWT signed with
 * its private key is exchanged for a one-hour OAuth access token, cached in the
 * file cache. No SDK dependency.
 */
class FcmClient
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private ?array $credentials = null;

    /** True when the service account file is present and readable. */
    public function configured(): bool
    {
        try {
            $this->credentials();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Send one message. $message is the FCM v1 "message" object without "token".
     *
     * @return string 'ok', 'invalid' (token no longer valid: delete it) or 'error'
     */
    public function send(string $token, array $message): string
    {
        try {
            $creds = $this->credentials();
            $response = Http::timeout(8)
                ->withToken($this->accessToken())
                ->post("https://fcm.googleapis.com/v1/projects/{$creds['project_id']}/messages:send", [
                    'message' => ['token' => $token] + $message,
                ]);

            if ($response->successful()) {
                return 'ok';
            }

            $status = $response->json('error.status');
            $detail = collect($response->json('error.details', []))->pluck('errorCode')->filter()->first();
            if ($response->status() === 404 || $detail === 'UNREGISTERED' || ($status === 'INVALID_ARGUMENT' && str_contains((string) $response->json('error.message'), 'token'))) {
                return 'invalid';
            }
            if ($response->status() === 401) {
                Cache::store('file')->forget($this->cacheKey());
            }
            Log::warning('FCM send failed', ['status' => $response->status(), 'error' => $response->json('error.message')]);

            return 'error';
        } catch (\Throwable $e) {
            Log::warning('FCM send failed: ' . $e->getMessage());

            return 'error';
        }
    }

    private function credentials(): array
    {
        if ($this->credentials) {
            return $this->credentials;
        }
        $path = config('services.fcm.credentials');
        if (!$path || !is_readable($path)) {
            throw new RuntimeException('Firebase service account file not found: ' . $path);
        }
        $json = json_decode(file_get_contents($path), true);
        if (empty($json['client_email']) || empty($json['private_key']) || empty($json['project_id'])) {
            throw new RuntimeException('Firebase service account file is incomplete.');
        }

        return $this->credentials = $json;
    }

    private function cacheKey(): string
    {
        return 'fcm_access_token_' . md5($this->credentials()['client_email']);
    }

    private function accessToken(): string
    {
        return Cache::store('file')->remember($this->cacheKey(), 3300, function () {
            $creds = $this->credentials();
            $now = time();
            $tokenUri = $creds['token_uri'] ?? 'https://oauth2.googleapis.com/token';

            $segments = [
                $this->base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
                $this->base64url(json_encode([
                    'iss' => $creds['client_email'],
                    'scope' => self::SCOPE,
                    'aud' => $tokenUri,
                    'iat' => $now,
                    'exp' => $now + 3600,
                ])),
            ];
            $signature = '';
            if (!openssl_sign(implode('.', $segments), $signature, $creds['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Could not sign the Firebase token request.');
            }
            $segments[] = $this->base64url($signature);

            $response = Http::asForm()->timeout(8)->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => implode('.', $segments),
            ]);
            if (!$response->successful() || !$response->json('access_token')) {
                throw new RuntimeException('Firebase token request failed: ' . $response->status());
            }

            return $response->json('access_token');
        });
    }

    private function base64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
