<?php

namespace App\Providers;

use App\Http\ApiError;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\MySqlConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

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

        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $this->ensureReadCommitted($event->connection);
        });
    }

    /**
     * Booking is only correct under READ COMMITTED (see config/database.php and M03 03.8).
     * Ask the server what this session really got, instead of trusting the config, and stop if it is anything else.
     *
     * @throws RuntimeException
     */
    public function ensureReadCommitted(Connection $connection): void
    {
        if (! $connection instanceof MySqlConnection) {
            return;
        }

        // MariaDB before 11.1 only knows the old name of the variable.
        $variable = $connection->isMaria() ? '@@session.tx_isolation' : '@@session.transaction_isolation';
        $level = $connection->selectOne("select {$variable} as level")->level;

        if ($level !== 'READ-COMMITTED') {
            throw new RuntimeException(sprintf(
                'Database connection [%s] runs %s, but bookings need READ COMMITTED: under REPEATABLE READ, '
                .'locks on other journeys\' berths give false "sold out" answers. Set isolation_level to READ COMMITTED in config/database.php.',
                $connection->getName(),
                $level,
            ));
        }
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
