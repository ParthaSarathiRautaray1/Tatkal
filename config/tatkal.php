<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Booking rate limit
    |--------------------------------------------------------------------------
    |
    | How many POST /api/v1/bookings one user may send per minute before the
    | API answers 429. Set to 0 to switch the limit off, e.g. for a k6 rush
    | where 5,000 users fire about 30,000 requests in a minute.
    |
    */

    'booking_rate_limit_per_minute' => (int) env('TATKAL_BOOKING_RATE_LIMIT', 10),

    /*
    |--------------------------------------------------------------------------
    | Login / register rate limit
    |--------------------------------------------------------------------------
    |
    | Attempts per minute for one email from one IP, against password guessing.
    |
    */

    'auth_rate_limit_per_minute' => (int) env('TATKAL_AUTH_RATE_LIMIT', 5),

    /*
    |--------------------------------------------------------------------------
    | Idempotency keys (POST /api/v1/bookings)
    |--------------------------------------------------------------------------
    |
    | ttl_hours: how long a key is remembered. A retry with the same key inside
    | this window gets the saved response instead of a second booking.
    |
    | stale_after_seconds: a key still PROCESSING after this long is treated as
    | left behind by a crashed request, and the next retry may take it over.
    |
    */

    'idempotency_key_ttl_hours' => (int) env('TATKAL_IDEMPOTENCY_TTL_HOURS', 24),

    'idempotency_stale_after_seconds' => (int) env('TATKAL_IDEMPOTENCY_STALE_AFTER', 60),

    /*
    |--------------------------------------------------------------------------
    | Deadlock retries
    |--------------------------------------------------------------------------
    |
    | When two transactions wait for each other, MySQL rolls one back with
    | error 1213 ("try restarting transaction"). Booking and cancelling run
    | the whole transaction again, up to this many attempts in all. 1 = no retry.
    | Booking uses the same limit when the last berths are locked by others but
    | not sold yet; after the last attempt it answers 503 busy_try_again.
    |
    */

    'deadlock_attempts' => (int) env('TATKAL_DEADLOCK_ATTEMPTS', 3),

];
