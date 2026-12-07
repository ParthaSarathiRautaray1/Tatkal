<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Passenger;
use App\Models\Seat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BookingController extends Controller
{
    private const FARE_PER_PASSENGER = 150000;

    /**
     * GET /api/v1/bookings: the logged-in user's own bookings, newest first, 20 a page.
     */
    public function index(Request $request): JsonResponse
    {
        $bookings = Booking::where('user_id', $request->user()->id)
            ->with('journey.train')
            ->withCount('passengers')
            ->latest('id')
            ->paginate(20)
            ->through(fn (Booking $booking) => [
                'pnr' => $booking->pnr,
                'status' => $booking->status,
                'train' => $booking->journey->train->train_no.' '.$booking->journey->train->name,
                'date' => $booking->journey->journey_date->toDateString(),
                'passengers' => $booking->passengers_count,
                'fare' => $booking->fare_paise / 100,
            ]);

        return response()->json($bookings);
    }

    // POST /api/v1/bookings
    public function store(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'error' => 'Unauthenticated',
            ], 401);
        }

        $data = $request->validate([
            'journey_id' => 'required|integer',
            'passengers' => 'required|array|min:1|max:4',
            'passengers.*.name' => 'required|string|max:60',
            'passengers.*.age' => 'required|integer|min:1|max:120',
        ]);

        $passengers = $data['passengers'];
        $count = count($passengers);

        // Step 1: Find available seats
        $seats = Seat::where('journey_id', $data['journey_id'])
            ->where('quota', 'TQ')
            ->where('status', 'AVAILABLE')
            ->limit($count)
            ->get();

        if ($seats->count() < $count) {
            return response()->json([
                'error' => 'Not enough seats available',
            ], 409);
        }

        // Step 2: Simulate some processing time
        usleep(50000);

        // Step 3: Create booking
        $booking = Booking::create([
            'pnr' => (string) random_int(1000000000, 9999999999),
            'user_id' => $user->id,
            'journey_id' => $data['journey_id'],
            'status' => 'CONFIRMED',
            'fare_paise' => self::FARE_PER_PASSENGER * $count,
        ]);

        // Step 4: Attach seats to booking
        $booking->seats()->attach($seats->pluck('id'));

        // Step 5: Mark seats as booked
        Seat::whereIn('id', $seats->pluck('id'))
            ->update([
                'status' => 'BOOKED',
                'booking_id' => $booking->id,
            ]);

        // Step 6: Save passengers
        foreach ($passengers as $index => $passenger) {
            Passenger::create([
                'booking_id' => $booking->id,
                'name' => $passenger['name'],
                'age' => $passenger['age'],
                'seat_id' => $seats[$index]->id,
            ]);
        }

        return response()->json([
            'pnr' => $booking->pnr,
            'status' => $booking->status,
            'berths' => $seats->map(
                fn ($seat) => "{$seat->coach}-{$seat->berth}"
            ),
        ], 201);
    }

    public function show(string $pnr)
    {
        $booking = Booking::where('pnr', $pnr)

            // nested relationship loading 1st load passengers then load the belonging seat to each passenger
            ->with(['passengers.seat', 'journey.train'])
            ->firstOrFail();

        return response()->json([
            'pnr' => $booking->pnr,
            'status' => $booking->status,

            'train' => $booking->journey->train->train_no
                .' '.
                $booking->journey->train->name,

            'date' => $booking->journey->journey_date->toDateString(),

            'fare' => $booking->fare_paise / 100,

            'passengers' => $booking->passengers->map(fn ($p) => [
                'name' => $p->name,
                'age' => $p->age,
                'berth' => $p->seat
                    ? "{$p->seat->coach}-{$p->seat->berth} ({$p->seat->berth_type})"
                    : null,
            ]),
        ]);
    }

    /**
     * PATCH /api/v1/bookings/{pnr} with {"status": "CANCELLED"}.
     *
     * Cancelling changes the booking's status; the booking itself stays (it is
     * still a record with a PNR), so this is an update, not a DELETE.
     */
    public function update(Request $request, string $pnr)
    {
        $request->validate([
            'status' => 'required|string|in:CANCELLED',
        ]);

        // Step 1: Find booking
        $booking = Booking::where('pnr', $pnr)->firstOrFail();

        // Step 2: Check booking status
        if ($booking->status === 'CANCELLED') {
            return response()->json([
                'error' => 'Booking is already cancelled',
            ], 409);
        }

        // Step 3: Cancel booking
        $booking->update([
            'status' => 'CANCELLED',
        ]);

        // Step 4: Release booked seats
        Seat::where('booking_id', $booking->id)
            ->update([
                'status' => 'AVAILABLE',
                'booking_id' => null,
            ]);

        // Step 5: Return response
        return response()->json([
            'message' => 'Booking cancelled successfully',
            'pnr' => $booking->pnr,
            'status' => $booking->status,
        ], 200);
    }
}
