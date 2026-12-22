<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Support\LoginThrottle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Carbon\Carbon;

class PwResetCtrl extends Controller
{
    public function sendResetLink(Request $request)
    {
        // Every request counts here (each one sends an email), so nobody can flood an
        // inbox or sweep the user list: 3 per email / 10 per IP every 15 minutes.
        $throttle = LoginThrottle::passwordReset();
        if ($wait = $throttle->lockedFor($request, $request->input('email'))) {
            return response()->json(['message' => $throttle->message($wait)], 429)
                ->header('Retry-After', (string) $wait);
        }
        $throttle->failed($request, $request->input('email'));

        $request->validate(['email' => 'required|string|email']);

        // Same answer whether or not the account exists, so this can't be used to find accounts
        $sent = response()->json(['message' => 'If that email has an account, a reset link has been sent to it.']);
        $user = $this->accountOf($request->email);
        if (!$user) {
            return $sent;
        }

        // Create a new token
        $token = Str::random(60);
        
        // Insert the token into the password_resets table
        DB::transaction(function () use ($user, $token) {
            // One at a time: a double click must not leave two tokens behind
            User::whereKey($user->id)->lockForUpdate()->first();
            DB::table('password_resets')->where('email', $user->email)->delete();
            DB::table('password_resets')->insert([
                'email' => $user->email,
                // Hashed: only the emailed link holds the token itself
                'token' => hash('sha256', $token),
                'created_at' => Carbon::now(),
            ]);
        });

        // To the address on the account, never the one typed in the request. Sent after the
        // response: a slow or failing mail server must not tell that the account exists.
        $email = $user->email;
        dispatch(function () use ($token, $email) {
            try {
                Mail::send('emails.password_reset', ['token' => $token, 'email' => $email], function ($message) use ($email) {
                    $message->to($email);
                    $message->subject('Password Reset Request');
                });
            } catch (\Throwable $e) {
                Log::error('Password reset email not sent: ' . $e->getMessage());
            }
        })->afterResponse();

        return $sent;
    }

    // Method to handle resetting the password
    public function resetPassword(Request $request)
    {
        // Wrong reset tokens count as failed attempts, so they can't be guessed.
        $throttle = LoginThrottle::passwordReset();
        if ($wait = $throttle->lockedFor($request, $request->input('email'))) {
            return response()->json(['message' => $throttle->message($wait)], 429)
                ->header('Retry-After', (string) $wait);
        }

        $request->validate([
            'email' => 'required|string|email',
            // Must be text: MySQL treats a JSON number 0 as equal to most tokens
            'token' => 'required|string',
            'password' => 'required|string|min:8',
        ]);
        $user = $this->accountOf($request->email);
        $reset = $user ? DB::table('password_resets')->where('email', $user->email)->get()
            ->first(fn ($row) => $this->sameEmail($row->email, $user->email)) : null;

        if (!$reset || !$user || !hash_equals((string) $reset->token, hash('sha256', $request->token))) {
            $throttle->failed($request, $request->input('email'));
            return response()->json(['message' => 'Invalid token.'], 422);
        }
        if (Carbon::parse($reset->created_at)->addMinutes(60)->isPast()) {
            return response()->json(['message' => 'This password reset token is invalid or expired.'], 422);
        }
        $user->password = Hash::make($request->password);
        $user->save();
        // Whoever had the old password is signed out everywhere.
        $user->signOutDevices();
        DB::table('password_resets')->where('email', $user->email)->delete();
        $throttle->succeeded($request->input('email'));

        return response()->json(['message' => 'Password reset successfully.']);
    }

    /** The account with exactly this email. MySQL alone also matches accented look-alikes. */
    private function accountOf(string $email): ?User
    {
        return User::where('email', $email)->get()->first(fn ($user) => $this->sameEmail($user->email, $email));
    }

    private function sameEmail(string $a, string $b): bool
    {
        return mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }
}
