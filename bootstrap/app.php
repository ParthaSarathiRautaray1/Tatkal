<?php

use App\Http\ApiError;
use App\Http\Middleware\AuthenticateTestUser;
use App\Http\Middleware\EnsureIdempotency;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Dev-only X-Test-User login; must run before auth:sanctum.
        $middleware->api(prepend: [AuthenticateTestUser::class]);

        // "idempotent" on a route: same Idempotency-Key header, same answer, no second booking.
        $middleware->alias(['idempotent' => EnsureIdempotency::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Every API error (422, 401, 403, 404, 409, 500...) in one JSON shape. See App\Http\ApiError.
        $exceptions->render(
            fn (Throwable $exception, Request $request) => $request->is('api/*')
                ? ApiError::fromException($exception)
                : null,
        );
    })->create();
