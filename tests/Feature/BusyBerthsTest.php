<?php

namespace Tests\Feature;

use App\Models\Journey;
use App\Models\Seat;
use App\Models\Train;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * SKIP LOCKED makes a berth that is only locked look sold. A buyer must not be told "sold out" for it.
 *
 * SQLite has no row locks, so a query grammar makes the locking read come back empty,
 * as if a rival held every berth, while normal reads still see them.
 */
class BusyBerthsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_buyer_gets_the_berth_when_the_rival_holding_it_lets_go(): void
    {
        $journey = $this->makeJourneyWithSeat('AVAILABLE');
        $locks = $this->rivalHoldsAllBerths(reads: 1);

        $this->book(User::factory()->create(), $journey)->assertCreated();

        $this->assertSame(2, $locks->lockingReads);
        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_berths_that_stay_locked_give_503_and_the_same_key_can_be_retried(): void
    {
        config(['tatkal.deadlock_attempts' => 3]);
        $journey = $this->makeJourneyWithSeat('AVAILABLE');
        $locks = $this->rivalHoldsAllBerths(reads: 3);
        $user = User::factory()->create();

        $this->book($user, $journey)
            ->assertStatus(503)
            ->assertHeader('Retry-After', '1')
            ->assertJsonPath('error.code', 'busy_try_again');

        $this->assertSame(3, $locks->lockingReads);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('idempotency_keys', 0);

        $this->book($user, $journey)->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
    }

    public function test_a_really_sold_out_train_gives_409_at_once_without_retrying(): void
    {
        $journey = $this->makeJourneyWithSeat('BOOKED');
        $locks = $this->rivalHoldsAllBerths(reads: 0);

        $this->book(User::factory()->create(), $journey)
            ->assertConflict()
            ->assertJsonPath('error.code', 'conflict');

        $this->assertSame(1, $locks->lockingReads);
    }

    /**
     * Make the first $reads locking reads find nothing.
     *
     * @return object{lockingReads: int}
     */
    private function rivalHoldsAllBerths(int $reads): object
    {
        $connection = DB::connection();
        $grammar = new class($connection) extends SQLiteGrammar
        {
            public int $lockingReads = 0;

            public int $emptyReads = 0;

            public function compileSelect(Builder $query): string
            {
                $sql = parent::compileSelect($query);

                if ($query->lock === null) {
                    return $sql;
                }

                $this->lockingReads++;

                return $this->lockingReads <= $this->emptyReads ? "select * from ({$sql}) where 0" : $sql;
            }
        };
        $grammar->emptyReads = $reads;
        $connection->setQueryGrammar($grammar);

        return $grammar;
    }

    private function book(User $user, Journey $journey): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/v1/bookings', [
            'journey_id' => $journey->id,
            'passengers' => [['name' => 'Ravi', 'age' => 30]],
        ], ['Idempotency-Key' => 'key-1']);
    }

    private function makeJourneyWithSeat(string $status): Journey
    {
        $train = Train::create(['train_no' => '12001', 'name' => 'Express 1']);
        $journey = Journey::create([
            'train_id' => $train->id,
            'journey_date' => '2026-12-07',
            'tatkal_opens_at' => '2026-12-06 10:00:00',
        ]);
        Seat::create([
            'journey_id' => $journey->id,
            'coach' => 'S1',
            'berth' => 1,
            'berth_type' => 'LB',
            'quota' => 'TQ',
            'status' => $status,
        ]);

        return $journey;
    }
}
