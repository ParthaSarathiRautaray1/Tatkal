<?php

namespace App\Providers;

use App\Http\ApiError;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
    }

    /**
     * Named limiters used by the "throttle:<name>" middleware in routes/api.php.
     * Going over a limit answers 429 in the standard error shape, with a Retry-After header.
     */
    private function configureRateLimiting(): void
    {
        // One user may try to book this many times a minute (0 = no limit).
        RateLimiter::for('bookings', function (Request $request): Limit {
            $perMinute = config('tatkal.booking_rate_limit_per_minute');

            if ($perMinute <= 0) {
                return Limit::none();
            }

            return Limit::perMinute($perMinute)
                // The route sits behind auth:sanctum, so there is always a user here.
                ->by('user:'.$request->user()->id)
                ->response(fn (Request $request, array $headers): JsonResponse => ApiError::response(
                    429,
                    'Too many booking attempts. Try again in '.$headers['Retry-After'].' seconds.',
                    headers: $headers,
                ));
        });

        // Login and register: per email and IP, so one attacker cannot guess passwords.
        RateLimiter::for('auth', function (Request $request): Limit {
            return Limit::perMinute(config('tatkal.auth_rate_limit_per_minute'))
                ->by(strtolower((string) $request->input('email')).'|'.$request->ip())
                ->response(fn (Request $request, array $headers): JsonResponse => ApiError::response(
                    429,
                    'Too many attempts. Try again in '.$headers['Retry-After'].' seconds.',
                    headers: $headers,
                ));
        });
    }
}
