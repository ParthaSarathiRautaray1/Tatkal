<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListBookingsRequest;
use App\Http\Requests\StoreBookingRequest;
use App\Http\Resources\BookingResource;
use App\Models\Booking;
use App\Models\Passenger;
use App\Models\Seat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Validation lives in App\Http\Requests, the JSON shape in App\Http\Resources,
 * who may touch a booking in App\Policies\BookingPolicy, and errors are thrown
 * (abort / firstOrFail / Gate::authorize) and formatted by App\Http\ApiError.
 */
class BookingController extends Controller
{
    private const FARE_PER_PASSENGER = 150000;

    /**
     * GET /api/v1/bookings: the logged-in user's own bookings, newest first.
     * Optional filters status and journey_id; cursor pagination (?cursor=, ?per_page=, see ListBookingsRequest).
     */
    public function index(ListBookingsRequest $request): AnonymousResourceCollection
    {
        $bookings = Booking::where('user_id', $request->user()->id)
            ->when($request->validated('status'), fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($request->validated('journey_id'), fn (Builder $query, int|string $journeyId) => $query->where('journey_id', $journeyId))
            ->with('journey.train')
            ->withCount('passengers')
            ->orderByDesc('id')
            ->cursorPaginate($request->perPage())
            ->withQueryString();

        // collection => want to return multiple bookings
        return BookingResource::collection($bookings);
    }

    /**
     * POST /api/v1/bookings
     */
    public function store(StoreBookingRequest $request): BookingResource
    {
        $data = $request->validated();
        $passengers = $data['passengers'];
        $count = count($passengers);

        $booking = DB::transaction(function () use ($request, $data, $passengers, $count): Booking {
            // Step 1: Find available seats and lock them (SELECT ... FOR UPDATE SKIP LOCKED).
            // Berths a rival is booking right now are skipped, so nobody waits: each request takes different ones.
            // Always lock in seat id order: two groups then never hold one berth each and wait for the other's (deadlock).
            $seats = Seat::where('journey_id', $data['journey_id'])
                ->where('quota', 'TQ')
                ->where('status', 'AVAILABLE')
                ->orderBy('id')
                ->limit($count)
                ->lock($this->freeSeatLock())
                ->get();

            if ($seats->count() < $count) {
                // SKIP LOCKED hides berths a rival holds but may still give back. Only a normal read can tell
                // "sold out" from "busy". Busy is a 503, which EnsureIdempotency retries and never remembers.
                if ($this->hasEnoughUnsoldSeats((int) $data['journey_id'], $count)) {
                    throw new ServiceUnavailableHttpException(1, 'Other people are booking these berths right now. Try again in a moment.');
                }

                abort(409, 'Not enough Tatkal seats left for '.$count.' passenger(s).');
            }

            // Step 2: Simulate some processing time before claiming the seats
            usleep(50000);

            // Step 3: Create booking
            $booking = Booking::create([
                'pnr' => (string) random_int(1000000000, 9999999999),
                'user_id' => $request->user()->id,
                'journey_id' => $data['journey_id'],
                'status' => 'CONFIRMED',
                'fare_paise' => self::FARE_PER_PASSENGER * $count,
            ]);

            // Step 4: Claim only seats that are still available.
            // The lock in step 1 should make a lost claim impossible; this check stays as a safety net.
            // claimedSeats stores number bcoz sql query return the number of row affect later we match with count to get appropriate bookings
            $claimedSeats = Seat::whereIn('id', $seats->pluck('id'))
                ->where('status', 'AVAILABLE')
                ->update([
                    'status' => 'BOOKED',
                    'booking_id' => $booking->id,
                ]);

            if ($claimedSeats !== $count) {
                abort(409, 'Not enough Tatkal seats left for '.$count.' passenger(s).');
            }

            // Step 5: Attach the seats after this request has claimed all of them.
            // Safety net: booking_seats.seat_id is unique, so the database refuses a berth someone
            try {
                $booking->seats()->attach($seats->pluck('id'));
            } catch (UniqueConstraintViolationException $exception) {
                report($exception);
                abort(409, 'One of these berths was just sold to someone else.');
            }

            // Step 6: Save passengers
            foreach ($passengers as $index => $passenger) {
                Passenger::create([
                    'booking_id' => $booking->id,
                    'name' => $passenger['name'],
                    'age' => $passenger['age'],
                    'seat_id' => $seats[$index]->id,
                ]);
            }

            return $booking;
        });

        // A resource for a model that was just created is sent with 201 Created.
        return BookingResource::make($booking->load(['journey.train', 'passengers.seat']));
    }

    /**
     * A plain read without a lock: it also sees berths locked by bookings that have not committed yet.
     */
    private function hasEnoughUnsoldSeats(int $journeyId, int $count): bool
    {
        return Seat::where('journey_id', $journeyId)
            ->where('quota', 'TQ')
            ->where('status', 'AVAILABLE')
            ->limit($count)
            ->pluck('id')
            ->count() >= $count;
    }

    /**
     * SKIP LOCKED needs MySQL 8.0.1 or MariaDB 10.6. Older servers reject it as a syntax error,
     * so there we return true, which is lockForUpdate(): still correct, but buyers queue.
     */
    private function freeSeatLock(): string|bool
    {
        $connection = DB::connection();

        if ($connection instanceof MySqlConnection
            && version_compare($connection->getServerVersion(), $connection->isMaria() ? '10.6.0' : '8.0.1', '<')) {
            return true;
        }

        return 'for update skip locked';
    }

    /**
     * GET /api/v1/bookings/{pnr}
     */
    public function show(string $pnr): BookingResource
    {
        $booking = Booking::where('pnr', $pnr)
            // nested relationship loading: load passengers, then each passenger's seat
            ->with(['passengers.seat', 'journey.train'])
            ->firstOrFail();

        // Someone else's PNR gets the same 404 as an unknown one (see BookingPolicy).
        Gate::authorize('view', $booking);

        return BookingResource::make($booking);
    }

    /**
     * POST /api/v1/bookings/{pnr}/cancel
     *
     * Cancelling is an action with side effects (berths go back to the quota),
     * so it is a POST to an action URL, not a field edit with PATCH.
     */
    public function cancel(string $pnr): BookingResource
    {
        // Step 1: Find booking
        $booking = Booking::where('pnr', $pnr)->firstOrFail();

        // Step 2: Only the owner may cancel; checked before the status, so a stranger
        // cannot even learn whether someone else's ticket is already cancelled.
        Gate::authorize('cancel', $booking);

        // Step 3: Check booking status
        if ($booking->status === 'CANCELLED') {
            abort(409, 'Booking '.$pnr.' is already cancelled.');
        }

        // All or nothing: a berth must never be AVAILABLE while booking_seats still holds it.
        // If MySQL picks this transaction as a deadlock victim, it was rolled back whole, so Laravel runs it again
        // (up to tatkal.deadlock_attempts times). Booking retries in EnsureIdempotency instead, which owns its transaction.
        DB::transaction(function () use ($booking): void {
            // Step 4: Cancel booking, but only if it is still the version we read above (optimistic locking).
            // No row is locked while we check; 0 rows updated means another request changed it first.
            $updatedRows = Booking::whereKey($booking->id)
                ->where('version', $booking->version)
                ->update([
                    'status' => 'CANCELLED',
                    'version' => $booking->version + 1,
                ]);

            if ($updatedRows === 0) {
                abort(409, 'Booking '.$booking->pnr.' was just changed by another request. Reload it and try again.');
            }

            // Step 5: Which berths does this ticket hold? booking_seats knows, and its primary key starts
            // with booking_id, so this is an index lookup. (seats.booking_id has no index: asking seats would scan 7.7M rows.)
            $seatIds = $booking->seats()->allRelatedIds();
            $passengerCount = $booking->passengers()->count();

            // Step 6: Let go of the berths: delete the "who holds it now" rows, then free exactly those seats by
            // primary key. A seat that no longer says it belongs to this booking is not touched.
            $booking->seats()->detach();

            $freedSeats = Seat::whereIn('id', $seatIds)
                ->where('booking_id', $booking->id)
                ->update([
                    'status' => 'AVAILABLE',
                    'booking_id' => null,
                ]);

         
            if ($passengerCount === 0 || $seatIds->count() !== $passengerCount || $freedSeats !== $passengerCount) {
                throw new RuntimeException(sprintf(
                    'Cancelling booking %s would free %d of its %d berths (booking_seats lists %d). Nothing was changed.',
                    $booking->pnr,
                    $freedSeats,
                    $passengerCount,
                    $seatIds->count(),
                ));
            }
        }, config('tatkal.deadlock_attempts'));

        // Step 7: Return the updated booking. The update above went straight to the database,
        // so $booking still holds the old status until it is refreshed.
        // make => want to return one booking
        return BookingResource::make($booking->refresh()->load(['journey.train', 'passengers.seat']));
    }
}
