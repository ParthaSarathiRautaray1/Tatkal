<?php

namespace App\Policies;

use App\Models\Booking;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * A booking belongs to the user who made it; nobody else may see or cancel it.
 *
 * Someone else's PNR is answered with 404 "Booking not found.", the same as a PNR
 * that does not exist, not 403. A 403 would confirm that the PNR is real, so anyone
 * could guess 10-digit numbers and learn which tickets exist.
 */
class BookingPolicy
{
    /**
     * GET /api/v1/bookings/{pnr}
     */
    public function view(User $user, Booking $booking): Response
    {
        return $this->ownerOnly($user, $booking);
    }

    /**
     * POST /api/v1/bookings/{pnr}/cancel
     */
    public function cancel(User $user, Booking $booking): Response
    {
        return $this->ownerOnly($user, $booking);
    }

    private function ownerOnly(User $user, Booking $booking): Response
    {
        return $booking->user_id === $user->id
            ? Response::allow()
            : Response::denyAsNotFound('Booking not found.');
    }
}
