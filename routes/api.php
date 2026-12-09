<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\JourneyController;
use App\Http\Controllers\Api\TimeController;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('v1.')->group(function () {

    // server clock for the countdown page (public)
    Route::get('/time', TimeController::class)->name('time');

    // auth (public: no token needed yet); throttled against password guessing
    Route::middleware('throttle:auth')->group(function () {
        Route::post('/register', [AuthController::class, 'register'])->name('register');
        Route::post('/login', [AuthController::class, 'login'])->name('login');
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/user', function (Request $request) {
            return UserResource::make($request->user());
        })->name('user');

        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

        // bookings
        Route::get('/bookings', [BookingController::class, 'index'])->name('bookings.index');
        // throttle first (retries count as attempts), then the Idempotency-Key check
        Route::post('/bookings', [BookingController::class, 'store'])->middleware(['throttle:bookings', 'idempotent'])->name('bookings.store');
        Route::get('/bookings/{pnr}', [BookingController::class, 'show'])->name('bookings.show');
        Route::post('/bookings/{pnr}/cancel', [BookingController::class, 'cancel'])->name('bookings.cancel');

        // journeys, and read-only views nested under one journey
        Route::get('/journeys', [JourneyController::class, 'index'])->name('journeys.index');
        Route::get('/journeys/{id}/availability', [JourneyController::class, 'availability'])->whereNumber('id')->name('journeys.availability');
        Route::get('/journeys/{id}/audit', [JourneyController::class, 'audit'])->whereNumber('id')->name('journeys.audit');
    });
});
