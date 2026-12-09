<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Limits failed sign-in attempts so passwords can't be guessed.
 *
 * Two counters, both counting failures only:
 * - per account (username / email): stops guessing one person's password;
 * - per client IP: stops one machine trying many accounts.
 *
 * Live sits behind Cloudflare, so the TCP peer is a Cloudflare edge shared by many
 * users; the visitor's address comes from CF-Connecting-IP. A forged header (only
 * possible by bypassing Cloudflare) can dodge the IP counter, never the per-account one.
 *
 * Counters live in the default cache store (file on live/dev).
 */
class LoginThrottle
{
    public function __construct(
        private string $scope,          // 'login' or 'reset'
        private int $maxPerAccount,
        private int $maxPerIp,
        private int $decaySeconds,
    ) {}

    public static function login(): self
    {
        return new self('login', 5, 20, 300);
    }

    public static function passwordReset(): self
    {
        return new self('reset', 3, 10, 900);
    }

    /** Seconds until the caller may try again, or 0 when not locked. */
    public function lockedFor(Request $request, ?string $account): int
    {
        $wait = 0;
        foreach ($this->limits($request, $account) as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max($wait, RateLimiter::availableIn($key));
            }
        }

        return $wait;
    }

    public function failed(Request $request, ?string $account): void
    {
        foreach (array_keys($this->limits($request, $account)) as $key) {
            RateLimiter::hit($key, $this->decaySeconds);
        }
    }

    /** A successful sign-in clears that account's counter (not the IP's). */
    public function succeeded(?string $account): void
    {
        if ($account !== null && $account !== '') {
            RateLimiter::clear($this->accountKey($account));
        }
    }

    public function message(int $seconds): string
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return "Too many attempts. Please wait {$minutes} minute".($minutes === 1 ? '' : 's').' and try again.';
    }

    public static function clientIp(Request $request): string
    {
        $cf = $request->header('CF-Connecting-IP');

        return $cf && filter_var($cf, FILTER_VALIDATE_IP) ? $cf : (string) $request->ip();
    }

    /** @return array<string, int> cache key => max failures */
    private function limits(Request $request, ?string $account): array
    {
        $limits = [$this->scope.':ip:'.self::clientIp($request) => $this->maxPerIp];
        if ($account !== null && $account !== '') {
            $limits[$this->accountKey($account)] = $this->maxPerAccount;
        }

        return $limits;
    }

    private function accountKey(string $account): string
    {
        return $this->scope.':account:'.sha1(Str::lower(trim($account)));
    }
}
