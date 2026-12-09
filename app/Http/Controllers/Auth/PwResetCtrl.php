<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Support\LoginThrottle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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

        $request->validate(['email' => 'required|email|exists:users,email']);

        // Create a new token
        $token = Str::random(60);
        
        // Insert the token into the password_resets table
        DB::table('password_resets')->updateOrInsert(
            ['email' => $request->email],
            ['token' => $token, 'created_at' => Carbon::now()]
        );

        // Send email to the user
        Mail::send('emails.password_reset', ['token' => $token, 'email' => $request->email], function($message) use ($request) {
            $message->to($request->email);
            $message->subject('Password Reset Request');
        });

        return response()->json(['message' => 'Reset link sent successfully.']);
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
            'email' => 'required|email|exists:users,email',
            'token' => 'required',
            'password' => 'required|min:8',
        ]);
        $reset = DB::table('password_resets')
            ->where('email', $request->email)
            ->where('token', $request->token)
            ->first();

        if (!$reset) {
            $throttle->failed($request, $request->input('email'));
            return response()->json(['message' => 'Invalid token.'], 422);
        }
        if (Carbon::parse($reset->created_at)->addMinutes(60)->isPast()) {
            return response()->json(['message' => 'This password reset token is invalid or expired.'], 422);
        }
        $user = User::where('email', $request->email)->first();
        $user->password = Hash::make($request->password);
        $user->save();
        // Whoever had the old password is signed out everywhere.
        $user->tokens()->delete();
        DB::table('password_resets')->where('email', $request->email)->delete();
        $throttle->succeeded($request->input('email'));

        return response()->json(['message' => 'Password reset successfully.']);
    }
}
