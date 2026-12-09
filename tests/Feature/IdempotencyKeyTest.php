<?php

namespace Tests\Feature;

use App\Models\IdempotencyKey;
use App\Models\Journey;
use App\Models\Passenger;
use App\Models\Seat;
use App\Models\Train;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * POST /api/v1/bookings with an Idempotency-Key: same key, same answer, one ticket.
 */
class IdempotencyKeyTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = '6f1c2e8a-3b4d-4e5f-9a0b-1c2d3e4f5a6b';

    public function test_a_retry_with_the_same_key_replays_the_first_booking_instead_of_booking_twice(): void
    {
        $journey = $this->makeJourneyWithSeats(4);
        $user = User::factory()->create();

        $first = $this->book($user, self::KEY, $this->body($journey))
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');

        $second = $this->book($user, self::KEY, $this->body($journey))
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json(), $second->json());
        $this->assertDatabaseCount('bookings', 1);
        $this->assertSame(1, Seat::where('status', 'BOOKED')->count());
        $this->assertDatabaseHas('idempotency_keys', [
            'user_id' => $user->id,
            'key' => self::KEY,
            'status' => IdempotencyKey::COMPLETED,
            'response_code' => 201,
        ]);
    }

    public function test_the_order_of_fields_in_the_body_does_not_make_it_a_different_request(): void
    {
        $journey = $this->makeJourneyWithSeats(1);
        $user = User::factory()->create();

        $this->book($user, self::KEY, [
            'journey_id' => $journey->id,
            'passengers' => [['name' => 'Asha', 'age' => 30]],
        ])->assertCreated();

        $this->book($user, self::KEY, [
            'passengers' => [['age' => 30, 'name' => 'Asha']],
            'journey_id' => $journey->id,
        ])->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_reusing_a_key_with_a_different_body_is_422_and_books_nothing_new(): void
    {
        $journey = $this->makeJourneyWithSeats(4);
        $user = User::factory()->create();

        $this->book($user, self::KEY, $this->body($journey, 'Asha'))->assertCreated();

        $this->book($user, self::KEY, $this->body($journey, 'Ravi'))
            ->assertUnprocessable()
            ->assertJsonPath('error.status', 422)
            ->assertJsonPath('error.code', 'idempotency_key_reused')
            ->assertJsonPath('error.message', fn (string $message) => str_contains($message, 'different request body'));

        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_keys_are_per_user_so_another_user_never_sees_my_booking(): void
    {
        $journey = $this->makeJourneyWithSeats(4);
        $asha = User::factory()->create();
        $ravi = User::factory()->create();

        $ashaPnr = $this->book($asha, self::KEY, $this->body($journey))->assertCreated()->json('data.pnr');

        $raviResponse = $this->book($ravi, self::KEY, $this->body($journey))
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');

        $this->assertNotSame($ashaPnr, $raviResponse->json('data.pnr'));
        $this->assertDatabaseHas('bookings', ['pnr' => $raviResponse->json('data.pnr'), 'user_id' => $ravi->id]);
        $this->assertDatabaseCount('bookings', 2);
    }

    public function test_a_missing_or_malformed_key_is_400_and_books_nothing(): void
    {
        $journey = $this->makeJourneyWithSeats(1);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/bookings', $this->body($journey))
            ->assertBadRequest()
            ->assertExactJson(['error' => [
                'status' => 400,
                'code' => 'bad_request',
                'message' => 'Send an Idempotency-Key header (a new UUID for each booking attempt).',
            ]]);

        $this->book($user, str_repeat('a', 256), $this->body($journey))->assertBadRequest();
        $this->book($user, 'has spaces', $this->body($journey))->assertBadRequest();

        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('idempotency_keys', 0);
    }

    public function test_a_validation_error_frees_the_key_so_a_corrected_retry_can_book(): void
    {
        $journey = $this->makeJourneyWithSeats(1);
        $user = User::factory()->create();

        $this->book($user, self::KEY, ['journey_id' => $journey->id, 'passengers' => [['name' => 'Asha', 'age' => 2]]])
            ->assertUnprocessable();

        $this->assertDatabaseCount('idempotency_keys', 0);

        $this->book($user, self::KEY, $this->body($journey))
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');
    }

    public function test_a_sold_out_answer_is_remembered_and_replayed(): void
    {
        $journey = $this->makeJourneyWithSeats(0);
        $user = User::factory()->create();

        $this->book($user, self::KEY, $this->body($journey))->assertConflict();

        // A seat frees up, but a retry of the SAME attempt still gets the same answer.
        $this->makeSeat($journey, 1);

        $this->book($user, self::KEY, $this->body($journey))
            ->assertConflict()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('error.message', 'Not enough Tatkal seats left for 1 passenger(s).');

        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_a_second_request_while_the_first_is_still_running_is_409(): void
    {
        $journey = $this->makeJourneyWithSeats(4);
        $user = User::factory()->create();

        // Pretend the first request with this key has claimed it and is still booking.
        $this->book($user, self::KEY, $this->body($journey))->assertCreated();
        IdempotencyKey::query()->update(['status' => IdempotencyKey::PROCESSING, 'response_code' => null, 'response_body' => null]);

        $this->book($user, self::KEY, $this->body($journey))
            ->assertConflict()
            ->assertJsonPath('error.code', 'idempotency_key_in_progress')
            ->assertJsonPath('error.message', fn (string $message) => str_contains($message, 'already in progress'));

        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_a_key_stuck_in_processing_for_too_long_is_taken_over_by_the_retry(): void
    {
        $journey = $this->makeJourneyWithSeats(4);
        $user = User::factory()->create();

        $this->book($user, self::KEY, $this->body($journey))->assertCreated();

        // Its request "crashed" two minutes ago without finishing (stale after 60 s).
        DB::table('idempotency_keys')->update([
            'status' => IdempotencyKey::PROCESSING,
            'response_code' => null,
            'response_body' => null,
            'updated_at' => now()->subMinutes(2),
        ]);

        $this->book($user, self::KEY, $this->body($journey))
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');

        $this->assertSame(IdempotencyKey::COMPLETED, IdempotencyKey::sole()->status);
    }

    public function test_a_crash_mid_booking_leaves_no_half_booking_and_frees_the_key(): void
    {
        $journey = $this->makeJourneyWithSeats(1);
        $user = User::factory()->create();

        // Blow up after the booking row and seats are written, while saving passengers.
        Passenger::creating(fn () => throw new RuntimeException('disk full'));

        $this->book($user, self::KEY, $this->body($journey))
            ->assertServerError()
            ->assertJsonPath('error.status', 500);

        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('booking_seats', 0);
        $this->assertSame(1, Seat::where('status', 'AVAILABLE')->count());
        $this->assertDatabaseCount('idempotency_keys', 0);

        // The fault is gone: the client's retry with the same key now books.
        Passenger::flushEventListeners();

        $this->book($user, self::KEY, $this->body($journey))->assertCreated();
        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_an_expired_key_can_be_used_again_for_a_new_booking(): void
    {
        $journey = $this->makeJourneyWithSeats(4);
        $user = User::factory()->create();
        IdempotencyKey::factory()->completed()->expired()->create(['user_id' => $user->id, 'key' => self::KEY]);

        $this->book($user, self::KEY, $this->body($journey))
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');

        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_model_prune_deletes_only_expired_keys(): void
    {
        IdempotencyKey::factory()->completed()->expired()->create();
        $fresh = IdempotencyKey::factory()->completed()->create();

        $this->artisan('model:prune', ['--model' => IdempotencyKey::class])->assertSuccessful();

        $this->assertSame([$fresh->id], IdempotencyKey::pluck('id')->all());
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function book(User $user, string $key, array $body): TestResponse
    {
        return $this->actingAs($user)
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/bookings', $body);
    }

    /**
     * @return array{journey_id: int, passengers: array<int, array{name: string, age: int}>}
     */
    private function body(Journey $journey, string $name = 'Asha'): array
    {
        return ['journey_id' => $journey->id, 'passengers' => [['name' => $name, 'age' => 30]]];
    }

    private function makeJourneyWithSeats(int $seats): Journey
    {
        $train = Train::create(['train_no' => '12001', 'name' => 'Express 1']);
        $journey = Journey::create([
            'train_id' => $train->id,
            'journey_date' => '2026-12-07',
            'tatkal_opens_at' => '2026-12-06 10:00:00',
        ]);

        for ($berth = 1; $berth <= $seats; $berth++) {
            $this->makeSeat($journey, $berth);
        }

        return $journey;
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
