<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\IdempotencyKey;
use App\Models\Journey;
use App\Models\Seat;
use App\Models\Train;
use App\Models\User;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use PDOException;
use Tests\TestCase;

/**
 * When MySQL picks a booking or a cancel as a deadlock victim (error 1213), it is run again instead of failing with a 500.
 *
 * A real deadlock needs two MySQL connections (see the two-terminal steps in 03.7). Here a query throws
 * MySQL's own 1213 message instead. DatabaseMigrations, not RefreshDatabase: RefreshDatabase wraps each test
 * in a transaction, and Laravel never retries a nested transaction, because the deadlock already killed the outer one.
 */
class DeadlockRetryTest extends TestCase
{
    use DatabaseMigrations;

    private const DEADLOCK_MESSAGE = 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction';

    public function test_a_booking_that_loses_a_deadlock_is_run_again_and_succeeds(): void
    {
        $journey = $this->makeJourneyWithSeats(2);
        $user = User::factory()->create();
        $attempts = $this->deadlockOn('select', 'seats', times: 1);
        Exceptions::fake();

        $response = $this->book($user, $journey, 2, 'key-1');

        $response->assertCreated()->assertJsonCount(2, 'data.passengers');
        $this->assertSame(2, $attempts->count);
        Exceptions::assertReported(DeadlockException::class);
        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseCount('passengers', 2);
        $this->assertDatabaseCount('booking_seats', 2);
        $this->assertSame(2, Seat::where('status', 'BOOKED')->count());
        $this->assertDatabaseHas('idempotency_keys', ['key' => 'key-1', 'status' => IdempotencyKey::COMPLETED, 'response_code' => 201]);
    }

    public function test_a_booking_that_keeps_deadlocking_gets_503_and_the_same_key_can_be_retried(): void
    {
        config(['tatkal.deadlock_attempts' => 3]);
        $journey = $this->makeJourneyWithSeats(1);
        $user = User::factory()->create();
        $attempts = $this->deadlockOn('select', 'seats', times: 3);
        Exceptions::fake();

        $this->book($user, $journey, 1, 'key-1')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '1')
            ->assertJsonPath('error.code', 'busy_try_again');

        $this->assertSame(3, $attempts->count);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('passengers', 0);
        $this->assertDatabaseCount('idempotency_keys', 0);
        $this->assertDatabaseHas('seats', ['status' => 'AVAILABLE', 'booking_id' => null]);

        // The deadlocks are over; a retry with the same key is a fresh attempt, not a replayed 503.
        $this->book($user, $journey, 1, 'key-1')
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');
    }

    public function test_a_cancel_that_loses_a_deadlock_is_run_again_and_succeeds(): void
    {
        $journey = $this->makeJourneyWithSeats(2);
        $user = User::factory()->create();
        $pnr = $this->book($user, $journey, 2, 'key-1')->assertCreated()->json('data.pnr');
        $attempts = $this->deadlockOn('update', 'bookings', times: 1);

        $this->actingAs($user)->postJson("/api/v1/bookings/{$pnr}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');

        $this->assertSame(2, $attempts->count);
        // version went up once: the rolled-back first attempt left nothing behind.
        $this->assertDatabaseHas('bookings', ['pnr' => $pnr, 'status' => 'CANCELLED', 'version' => 2]);
        $this->assertDatabaseCount('booking_seats', 0);
        $this->assertSame(2, Seat::where('status', 'AVAILABLE')->whereNull('booking_id')->count());
    }

    /**
     * Make the first $times matching queries fail like a MySQL deadlock victim.
     * The query has already run, so this also proves the rollback undoes it.
     *
     * @return object{count: int} how many times the query ran
     */
    private function deadlockOn(string $verb, string $table, int $times): object
    {
        $attempts = new class
        {
            public int $count = 0;
        };

        DB::listen(function (QueryExecuted $query) use ($verb, $table, $times, $attempts): void {
            if (! str_starts_with($query->sql, $verb) || ! str_contains($query->sql, '"'.$table.'"')) {
                return;
            }

            if ($verb === 'select' && ! in_array('AVAILABLE', $query->bindings, true)) {
                return;
            }

            $attempts->count++;

            if ($attempts->count <= $times) {
                throw new PDOException(self::DEADLOCK_MESSAGE);
            }
        });

        return $attempts;
    }

    private function book(User $user, Journey $journey, int $passengerCount, string $key): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/v1/bookings', [
            'journey_id' => $journey->id,
            'passengers' => array_fill(0, $passengerCount, ['name' => 'Asha', 'age' => 30]),
        ], ['Idempotency-Key' => $key]);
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
