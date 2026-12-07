<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * The one clock everyone counts down to. Browser clocks drift by seconds,
 * so the countdown page asks the server for the time instead.
 */
class TimeController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $now = now();

        return response()->json(['data' => [
            'epoch_ms' => $now->getTimestampMs(),
            'utc' => $now->copy()->utc()->toIso8601String(),
            'ist' => $now->copy()->setTimezone('Asia/Kolkata')->toIso8601String(),
        ]]);
    }
}
