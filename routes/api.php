<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\JourneyController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// auth (public: no token needed yet)
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);

    // booking
    Route::post('/bookings', [BookingController::class, 'store']);
    Route::get('/bookings/{pnr}', [BookingController::class, 'show']);
    Route::patch('/bookings/{pnr}/cancel', [BookingController::class, 'cancel']);

    // journey
    Route::get('/journeys', [JourneyController::class, 'index']);
    Route::get('/journeys/{id}/availability', [JourneyController::class, 'availability']);

});
