<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dev-only login for load tests: a request carrying "X-Test-User: N" is treated
 * as user N, so k6 can act as thousands of different users without tokens.
 *
 * Active only when APP_ENV=local. In any other environment the header is ignored.
 */
class AuthenticateTestUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $testUserId = $request->header('X-Test-User');

        if (app()->environment('local') && $testUserId !== null && ctype_digit($testUserId)) {
            $user = User::find((int) $testUserId);

            if ($user !== null) {
                // auth:sanctum asks the sanctum guard for its user; we hand it one directly.
                Auth::guard('sanctum')->setUser($user);
            }
        }

        return $next($request);
    }
}
