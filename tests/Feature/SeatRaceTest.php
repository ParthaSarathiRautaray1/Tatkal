<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Journey;
use App\Models\Seat;
use App\Models\Train;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The M03 rule: no berth is ever sold twice.
 *
 * PHPUnit runs one request at a time, so the Run B race is replayed by letting a rival
 * take the berth right after POST /bookings has read it as AVAILABLE and before it claims it.
 * Since 03.4 the row lock stops that rival on MySQL; here it stands in for a missing lock, so the
 * safety nets behind it stay tested. The rival shares the test's database connection, so a 409
 * rolls the rival's rows back too; only the loser's answer and leftovers are checked here. Real parallel load is loadtest/rush.js.
 */
class SeatRaceTest extends TestCase
{
    use RefreshDatabase;

    private bool $hasRivalBooked = false;

    public function test_a_berth_taken_between_the_read_and_the_claim_is_not_sold_twice(): void
    {
        $journey = $this->makeJourney();
        $berth = $this->makeSeat($journey, 1);
        $this->rivalTakesAfterRead($journey, $berth);
        $loser = User::factory()->create();
        Exceptions::fake();

        $response = $this->book($loser, $journey, 1);

        $this->assertTrue($this->hasRivalBooked, 'The rival never ran, so the race was not replayed.');
        $this->assertNoBerthSoldTwice($journey);
        $response->assertConflict()->assertJsonPath('error.code', 'conflict');
        $this->assertNothingLeftBehind($loser);
        Exceptions::assertNothingReported();
    }

    public function test_a_group_that_loses_one_berth_gets_none_of_them(): void
    {
        $journey = $this->makeJourney();
        $this->makeSeat($journey, 1);
        $contestedBerth = $this->makeSeat($journey, 2);
        $this->rivalTakesAfterRead($journey, $contestedBerth);
        $loser = User::factory()->create();
        Exceptions::fake();

        $response = $this->book($loser, $journey, 2);

        $this->assertTrue($this->hasRivalBooked, 'The rival never ran, so the race was not replayed.');
        $this->assertNoBerthSoldTwice($journey);
        $response->assertConflict()->assertJsonPath('error.code', 'conflict');
        $this->assertNothingLeftBehind($loser);
        Exceptions::assertNothingReported();
        $this->assertDatabaseHas('seats', ['journey_id' => $journey->id, 'berth' => 1, 'status' => 'AVAILABLE', 'booking_id' => null]);
    }

    /**
     * SQLite has no row locks and drops FOR UPDATE from the SQL, so this grammar leaves a comment
     * in its place. It proves the lock is asked for; the skipping itself needs MySQL and parallel requests.
     */
    public function test_the_free_berths_are_locked_and_berths_locked_by_others_are_skipped(): void
    {
        $journey = $this->makeJourney();
        $this->makeSeat($journey, 1);
        $connection = DB::connection();
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
        {
            protected function compileLock(Builder $query, $value): string
            {
                return '/* '.($value === true ? 'for update' : $value).' */';
            }
        });
        $freeBerthReads = [];
        DB::listen(function (QueryExecuted $query) use (&$freeBerthReads): void {
            if ($this->isFreeBerthRead($query)) {
                $freeBerthReads[] = $query->sql;
            }
        });

        $this->book(User::factory()->create(), $journey, 1)->assertCreated();

        $this->assertCount(1, $freeBerthReads);
        $this->assertStringEndsWith('/* for update skip locked */', $freeBerthReads[0]);
        $this->assertStringContainsString('order by "id" asc', $freeBerthReads[0], 'Berths must be locked in id order, or two groups can deadlock.');
    }

    public function test_more_buyers_than_berths_sells_each_berth_exactly_once(): void
    {
        $journey = $this->makeJourney();
        foreach ([1, 2, 3] as $berth) {
            $this->makeSeat($journey, $berth);
        }

        foreach ([201, 201, 201, 409, 409] as $expectedStatus) {
            $this->book(User::factory()->create(), $journey, 1)->assertStatus($expectedStatus);
        }

        $this->assertNoBerthSoldTwice($journey)
            ->assertJsonPath('data.summary.confirmed_bookings', 3)
            ->assertJsonPath('data.summary.berths_sold', 3)
            ->assertJsonPath('data.summary.available', 0);
    }

    public function test_the_database_refuses_a_berth_that_is_already_held_even_if_the_seat_says_available(): void
    {
        $journey = $this->makeJourney();
        $berth = $this->makeSeat($journey, 1);
        $holder = User::factory()->create();
        $this->book($holder, $journey, 1)->assertCreated();
        // A buggy script frees the berth without cancelling the booking, so the step 4 claim succeeds.
        $berth->refresh()->update(['status' => 'AVAILABLE', 'booking_id' => null]);
        $loser = User::factory()->create();
        Exceptions::fake();

        $this->book($loser, $journey, 1)
            ->assertConflict()
            ->assertJsonPath('error.code', 'conflict')
            ->assertJsonPath('error.message', 'One of these berths was just sold to someone else.');

        Exceptions::assertReported(UniqueConstraintViolationException::class);
        $this->assertDatabaseMissing('bookings', ['user_id' => $loser->id]);
        $this->assertDatabaseCount('passengers', 1);
        $this->assertNoBerthSoldTwice($journey)->assertJsonPath('data.summary.confirmed_bookings', 1);
    }

    public function test_a_cancelled_berth_can_be_sold_again_and_the_old_ticket_keeps_its_history(): void
    {
        $journey = $this->makeJourney();
        $berth = $this->makeSeat($journey, 1);
        $asha = User::factory()->create();
        $ravi = User::factory()->create();

        $oldPnr = $this->book($asha, $journey, 1)->assertCreated()->json('data.pnr');
        $this->actingAs($asha)->postJson("/api/v1/bookings/{$oldPnr}/cancel")->assertOk();
        $this->assertDatabaseCount('booking_seats', 0);

        $newPnr = $this->book($ravi, $journey, 1)->assertCreated()->json('data.pnr');

        $this->assertDatabaseCount('booking_seats', 1);
        $this->assertDatabaseHas('booking_seats', [
            'booking_id' => Booking::where('pnr', $newPnr)->value('id'),
            'seat_id' => $berth->id,
        ]);
        $this->assertNoBerthSoldTwice($journey)->assertJsonPath('data.summary.confirmed_bookings', 1);
        $this->actingAs($asha)->getJson("/api/v1/bookings/{$oldPnr}")
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.passengers.0.berth', 'S1-1');
    }

    /**
     * Once, straight after the booking endpoint reads the free berths, sell $berth to someone else.
     */
    private function rivalTakesAfterRead(Journey $journey, Seat $berth): void
    {
        $rival = User::factory()->create();

        DB::listen(function (QueryExecuted $query) use ($journey, $berth, $rival): void {
            if ($this->hasRivalBooked || ! $this->isFreeBerthRead($query)) {
                return;
            }

            $this->hasRivalBooked = true;
            $booking = Booking::create([
                'pnr' => '9999999999',
                'user_id' => $rival->id,
                'journey_id' => $journey->id,
                'status' => 'CONFIRMED',
                'fare_paise' => 150000,
            ]);
            $berth->update(['status' => 'BOOKED', 'booking_id' => $booking->id]);
            $booking->seats()->attach($berth->id);
        });
    }

    private function isFreeBerthRead(QueryExecuted $query): bool
    {
        return str_starts_with($query->sql, 'select')
            && str_contains($query->sql, 'seats')
            && in_array('AVAILABLE', $query->bindings, true);
    }

    private function assertNoBerthSoldTwice(Journey $journey): TestResponse
    {
        return $this->actingAs(User::factory()->create())
            ->getJson("/api/v1/journeys/{$journey->id}/audit")
            ->assertOk()
            ->assertJsonPath('data.summary.berths_sold_twice', 0)
            ->assertJsonPath('data.summary.passengers_without_own_berth', 0);
    }

    private function assertNothingLeftBehind(User $loser): void
    {
        $this->assertDatabaseMissing('bookings', ['user_id' => $loser->id]);
        $this->assertDatabaseCount('passengers', 0);
        $this->assertDatabaseCount('booking_seats', 0);
    }

    private function book(User $user, Journey $journey, int $passengerCount): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/v1/bookings', [
            'journey_id' => $journey->id,
            'passengers' => array_fill(0, $passengerCount, ['name' => 'Asha', 'age' => 30]),
        ], ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function makeJourney(): Journey
    {
        $train = Train::create(['train_no' => '12001', 'name' => 'Express 1']);

        return Journey::create([
            'train_id' => $train->id,
            'journey_date' => '2026-12-07',
            'tatkal_opens_at' => '2026-12-06 10:00:00',
        ]);
    }

    private function makeSeat(Journey $journey, int $berth): Seat
    {
        return Seat::create([
            'journey_id' => $journey->id,
            'coach' => 'S1',
            'berth' => $berth,
            'berth_type' => 'LB',
            'quota' => 'TQ',
            'status' => 'AVAILABLE',
        ]);
    }
}
