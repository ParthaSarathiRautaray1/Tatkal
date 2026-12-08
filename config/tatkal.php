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

];
