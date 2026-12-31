<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Journey;
use App\Models\Passenger;
use App\Models\Seat;
use App\Models\Train;
use App\Models\User;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Optimistic locking on cancel (03.6): a cancel based on an old read of the booking must lose.
 *
 * PHPUnit runs one request at a time, so the race is replayed by changing the booking
 * right after the cancel endpoint has read it and before it writes.
 */
class CancelRaceTest extends TestCase
{
    use RefreshDatabase;

    private const PNR = '1111111111';

    private bool $hasRivalRun = false;

    public function test_a_cancel_raises_the_version(): void
    {
        $booking = $this->makeBookingWithSeat();
        $this->assertSame(1, $booking->version);

        $this->actingAs(User::findOrFail($booking->user_id))
            ->postJson('/api/v1/bookings/'.self::PNR.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');

        $this->assertSame(2, $booking->refresh()->version);
    }

    public function test_when_two_cancels_read_the_same_booking_only_the_first_one_wins(): void
    {
        $booking = $this->makeBookingWithSeat();
        $this->afterCancelReadsTheBooking(function () use ($booking): void {
            DB::table('bookings')->where('id', $booking->id)->update(['status' => 'CANCELLED', 'version' => 2]);
        });

        $this->assertCancelLoses($booking);

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'CANCELLED', 'version' => 2]);
    }

    /**
     * The status is still CONFIRMED here, so checking only the status would miss this change.
     */
    public function test_a_cancel_loses_to_any_other_change_and_keeps_the_berth(): void
    {
        $booking = $this->makeBookingWithSeat();
        $this->afterCancelReadsTheBooking(function () use ($booking): void {
            DB::table('bookings')->where('id', $booking->id)->update(['fare_paise' => 99000, 'version' => 2]);
        });

        $this->assertCancelLoses($booking);

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'CONFIRMED', 'fare_paise' => 99000, 'version' => 2]);
        $this->assertDatabaseHas('seats', ['booking_id' => $booking->id, 'status' => 'BOOKED']);
        $this->assertDatabaseHas('booking_seats', ['booking_id' => $booking->id]);
    }

    private function assertCancelLoses(Booking $booking): void
    {
        $response = $this->actingAs(User::findOrFail($booking->user_id))
            ->postJson('/api/v1/bookings/'.self::PNR.'/cancel');

        $this->assertTrue($this->hasRivalRun, 'The rival never ran, so the race was not replayed.');
        $response->assertConflict()
            ->assertJsonPath('error.code', 'conflict')
            ->assertJsonPath('error.message', 'Booking '.self::PNR.' was just changed by another request. Reload it and try again.');
    }

    /**
     * Run $rival once, straight after the cancel endpoint reads the booking by its PNR.
     */
    private function afterCancelReadsTheBooking(Closure $rival): void
    {
        DB::listen(function (QueryExecuted $query) use ($rival): void {
            if ($this->hasRivalRun
                || ! str_starts_with($query->sql, 'select')
                || ! in_array(self::PNR, $query->bindings, true)) {
                return;
            }

            $this->hasRivalRun = true;
            $rival();
        });
    }

    private function makeBookingWithSeat(): Booking
    {
        $train = Train::create(['train_no' => '12001', 'name' => 'Express 1']);
        $journey = Journey::create([
            'train_id' => $train->id,
            'journey_date' => '2026-12-07',
            'tatkal_opens_at' => '2026-12-06 10:00:00',
        ]);
        $booking = Booking::create([
            'pnr' => self::PNR,
            'user_id' => User::factory()->create()->id,
            'journey_id' => $journey->id,
            'status' => 'CONFIRMED',
            'fare_paise' => 150000,
        ]);
        $seat = Seat::create([
            'journey_id' => $journey->id,
            'coach' => 'S1',
            'berth' => 1,
            'berth_type' => 'LB',
            'quota' => 'TQ',
            'status' => 'BOOKED',
            'booking_id' => $booking->id,
        ]);
        $booking->seats()->attach($seat->id);
        // Every real booking has one passenger per berth; cancel checks that it frees that many (03.9).
        Passenger::create(['booking_id' => $booking->id, 'name' => 'Asha', 'age' => 30, 'seat_id' => $seat->id]);

        // The database fills in version, so read the row back.
        return $booking->refresh();
    }
}
