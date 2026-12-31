<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Journey;
use App\Models\Seat;
use App\Models\Train;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * Cancel vs book (M03 03.9): a cancelled berth comes back exactly once, quickly, and is never lost.
 *
 * The berths are found through booking_seats and freed by primary key, so a cancel never scans the
 * unindexed seats table. If the records disagree, the whole cancel is undone instead of keeping a berth BOOKED forever.
 */
class CancelFreesBerthsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_cancel_frees_its_berths_by_primary_key_without_scanning_seats(): void
    {
        $journey = $this->makeJourneyWithSeats(3);
        $user = User::factory()->create();
        $pnr = $this->book($user, $journey, 2)->assertCreated()->json('data.pnr');
        $seatWrites = [];
        DB::listen(function (QueryExecuted $query) use (&$seatWrites): void {
            if (str_starts_with($query->sql, 'update "seats"')) {
                $seatWrites[] = $query->sql;
            }
        });

        $this->cancel($user, $pnr)->assertOk()->assertJsonPath('data.status', 'CANCELLED');

        $this->assertCount(1, $seatWrites);
        $this->assertStringContainsString('"id" in (?, ?)', $seatWrites[0]);
        $this->assertSame(3, Seat::where('status', 'AVAILABLE')->whereNull('booking_id')->count());
        $this->assertDatabaseCount('booking_seats', 0);
    }

    public function test_berths_freed_by_a_cancel_are_sold_again_once_and_none_is_lost(): void
    {
        $journey = $this->makeJourneyWithSeats(3);
        $family = User::factory()->create();
        $pnr = $this->book($family, $journey, 2)->assertCreated()->json('data.pnr');
        $this->book(User::factory()->create(), $journey, 2)->assertConflict();

        $this->cancel($family, $pnr)->assertOk();

        $this->book(User::factory()->create(), $journey, 3)->assertCreated();
        $this->book(User::factory()->create(), $journey, 1)->assertConflict();
        $this->auditOf($journey)
            ->assertJsonPath('data.summary.confirmed_bookings', 1)
            ->assertJsonPath('data.summary.berths_sold', 3)
            ->assertJsonPath('data.summary.available', 0)
            ->assertJsonPath('data.summary.berths_sold_twice', 0)
            ->assertJsonPath('data.summary.berths_lost', 0);
        // The cancelled ticket keeps its history: two passengers, two berths.
        $this->actingAs($family)->getJson("/api/v1/bookings/{$pnr}")
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonCount(2, 'data.passengers');
    }

    public function test_a_berth_that_no_longer_points_at_the_booking_stops_the_cancel_instead_of_being_lost(): void
    {
        $journey = $this->makeJourneyWithSeats(2);
        $user = User::factory()->create();
        $pnr = $this->book($user, $journey, 2)->assertCreated()->json('data.pnr');
        $booking = Booking::where('pnr', $pnr)->firstOrFail();
        // A buggy script points one berth at another booking; the old cancel would have left it BOOKED forever.
        $brokenSeat = Seat::where('booking_id', $booking->id)->firstOrFail();
        $brokenSeat->update(['booking_id' => $booking->id + 1000]);
        Exceptions::fake();

        $this->cancel($user, $pnr)->assertStatus(500);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), 'would free 1 of its 2 berths'));
        $this->assertNothingChanged($booking, berthsStillBooked: 2);
    }

    public function test_a_missing_booking_seats_row_stops_the_cancel(): void
    {
        $journey = $this->makeJourneyWithSeats(2);
        $user = User::factory()->create();
        $pnr = $this->book($user, $journey, 2)->assertCreated()->json('data.pnr');
        $booking = Booking::where('pnr', $pnr)->firstOrFail();
        DB::table('booking_seats')->where('booking_id', $booking->id)->limit(1)->delete();
        Exceptions::fake();

        $this->cancel($user, $pnr)->assertStatus(500);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), '(booking_seats lists 1)'));
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'CONFIRMED', 'version' => 1]);
        $this->assertDatabaseCount('booking_seats', 1);
        $this->assertSame(2, Seat::where('status', 'BOOKED')->count());
    }

    public function test_a_booking_with_no_passengers_cannot_be_cancelled_into_a_lost_berth(): void
    {
        $journey = $this->makeJourneyWithSeats(1);
        $user = User::factory()->create();
        $pnr = $this->book($user, $journey, 1)->assertCreated()->json('data.pnr');
        $booking = Booking::where('pnr', $pnr)->firstOrFail();
        // Broken data: the berth still says BOOKED for this ticket, but nothing else knows about it.
        DB::table('booking_seats')->where('booking_id', $booking->id)->delete();
        DB::table('passengers')->where('booking_id', $booking->id)->delete();
        Exceptions::fake();

        $this->cancel($user, $pnr)->assertStatus(500);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), 'would free 0 of its 0 berths'));
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'CONFIRMED', 'version' => 1]);
        $this->assertSame(1, Seat::where('status', 'BOOKED')->where('booking_id', $booking->id)->count());
    }

    private function assertNothingChanged(Booking $booking, int $berthsStillBooked): void
    {
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'CONFIRMED', 'version' => 1]);
        $this->assertDatabaseCount('booking_seats', $berthsStillBooked);
        $this->assertSame($berthsStillBooked, Seat::where('status', 'BOOKED')->count());
    }

    private function book(User $user, Journey $journey, int $passengerCount): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/v1/bookings', [
            'journey_id' => $journey->id,
            'passengers' => array_fill(0, $passengerCount, ['name' => 'Asha', 'age' => 30]),
        ], ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function cancel(User $user, string $pnr): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/v1/bookings/{$pnr}/cancel");
    }

    private function auditOf(Journey $journey): TestResponse
    {
        return $this->actingAs(User::factory()->create())
            ->getJson("/api/v1/journeys/{$journey->id}/audit")
            ->assertOk();
    }

    private function makeJourneyWithSeats(int $seatCount): Journey
    {
        $train = Train::create(['train_no' => '12001', 'name' => 'Express 1']);
        $journey = Journey::create([
            'train_id' => $train->id,
            'journey_date' => '2026-12-07',
            'tatkal_opens_at' => '2026-12-06 10:00:00',
        ]);

        foreach (range(1, $seatCount) as $berth) {
            Seat::create([
                'journey_id' => $journey->id,
                'coach' => 'S1',
                'berth' => $berth,
                'berth_type' => 'LB',
                'quota' => 'TQ',
                'status' => 'AVAILABLE',
            ]);
        }

        return $journey;
    }
}
