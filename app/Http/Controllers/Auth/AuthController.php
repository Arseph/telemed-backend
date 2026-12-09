<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Auth;
use App\Models\User;
use App\Support\LoginThrottle;
use Rats\Zkteco\Lib\ZKTeco;
class AuthController extends Controller
{
    public function login(Request $request) {
        $request->validate([
        'username' => 'required|string',
        'password' => 'required|string'
        ]);

        // Failed attempts are limited per account and per IP (see LoginThrottle).
        $throttle = LoginThrottle::login();
        if ($wait = $throttle->lockedFor($request, $request->username)) {
            return response()->json(['message' => $throttle->message($wait)], 429)
                ->header('Retry-After', (string) $wait);
        }

        // Validate only: the API is token-based, so no session login is needed.
        $credentials = request(['username','password']);
        if(!Auth::validate($credentials))
        {
            $throttle->failed($request, $request->username);
            return response()->json([
                'message' => 'Unauthorized'
            ],401);
        }
        $throttle->succeeded($request->username);

        /** @var User $user */
        $user = Auth::getLastAttempted();

        // Deactivated accounts may not sign in. Their existing tokens are refused on
        // every request too (AppServiceProvider).
        if (!$user->isActive()) {
            return response()->json([
                'message' => 'This account has been deactivated. Please contact your administrator.',
                'deactivated' => true,
            ], 403);
        }

        $name = $user->fname.' '.$user->lname;
        // if ($user->tokens()->exists()) {
        //     return response()->json(['has_token' => true], 401);
        // }

        // Tokens expire: a normal sign-in lasts sanctum.session_hours (default 12);
        // with "Remember me" it lasts up to sanctum.expiration (default 30 days).
        $expiresAt = $request->boolean('remember')
            ? null
            : now()->addHours((int) config('sanctum.session_hours', 12));
        $tokenResult = $user->createToken('Personal Access Token', ['*'], $expiresAt);
        $token = $tokenResult->plainTextToken;

        return response()->json([
        'accessToken' =>$token,
        'token_type' => 'Bearer',
        'name' => $name,
        'picture' => $user && $user->picture ? url($user->picture) : null,
        'role' => $user?->level,
        ]);
    }

    // Alias kept so the /dbms/login route resolves to the same handler.
    public function dbmslogin(Request $request) {
        return $this->login($request);
    }
    // Behind auth:sanctum: revokes the token this request was made with.
    public function logout(Request $request) {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out successfully']);
    }

    // public function users(Request $request)
    // {
    //     $users = User::select(
    //             'users.id',
    //             'users.username',
    //             'users.fname',
    //             'users.mname',
    //             'users.lname',
    //             'users.level as role',
    //             'users.picture',
    //             'users.status',
    //             'users.title',
    //             'users.prefix',
    //             'users.contact',
    //             'users.email',
    //             'users.designation',
    //             'users.license_no',
    //             'users.accrediation_no as accred_no',
    //             'users.accrediation_validity as accred_validity',
    //             'facilities.facilityname as facility',
    //             'doctor_categories.category_name as doc_category'
    //         )
    //         ->leftJoin('facilities', 'users.facility_id', '=', 'facilities.id')
    //         ->leftJoin('doctor_categories', 'users.doc_cat_id', '=', 'doctor_categories.id') 
    //         ->orderBy('users.created_at', 'desc') // Most recent first
    //         ->get();

    //     return response()->json($users);
    // }
    // Behind auth:sanctum, which already answers 401 for a missing, expired, revoked
    // or deactivated token.
    public function validateToken() {
        return response()->json(['valid' => true]);
    }
}
