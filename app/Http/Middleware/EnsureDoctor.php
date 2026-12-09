<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureDoctor
{
    /**
     * Allow only users whose level is 'doctor'. Guards the patient medical
     * history, problem list and history snapshots. Must run after auth:sanctum.
     * Keep in sync with isDoctor() in the frontend's src/utils/roles.ts.
     */
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (!$user || $user->level !== 'doctor') {
            abort(403, 'Only doctors can access medical history.');
        }

        return $next($request);
    }
}
