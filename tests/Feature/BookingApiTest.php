<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Journey;
use App\Models\Passenger;
use App\Models\Seat;
use App\Models\Train;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class BookingApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_books_berths_and_returns_201_with_the_booking(): void
    {
        $journey = $this->makeJourney();
        $this->makeSeat($journey, 1);
        $this->makeSeat($journey, 2);
        $user = User::factory()->create();

        $response = $this->book($user, [
            'journey_id' => $journey->id,
            'passengers' => [
                ['name' => 'Asha', 'age' => 30, 'berth_preference' => 'lb'],
                ['name' => 'Ravi', 'age' => 34],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'CONFIRMED')
            ->assertJsonPath('data.fare_paise', 300000)
            ->assertJsonPath('data.journey.id', $journey->id)
            ->assertJsonPath('data.journey.date', '2026-12-07')
            ->assertJsonPath('data.journey.train.number', '12001')
            ->assertJsonPath('data.passengers.0.name', 'Asha')
            ->assertJsonPath('data.passengers.0.berth', 'S1-1')
            ->assertJsonPath('data.passengers.0.berth_type', 'LB')
            ->assertJsonPath('data.passengers.1.berth', 'S1-2')
            ->assertJsonMissingPath('data.passenger_count');

        $pnr = $response->json('data.pnr');
        $this->assertDatabaseHas('bookings', ['pnr' => $pnr, 'user_id' => $user->id]);
        $this->assertSame(0, Seat::where('status', 'AVAILABLE')->count());
    }

    public function test_store_returns_409_in_the_error_format_when_sold_out(): void
    {
        $journey = $this->makeJourney();
        $this->makeSeat($journey, 1);
        $user = User::factory()->create();

        $this->book($user, [
            'journey_id' => $journey->id,
            'passengers' => [['name' => 'Asha', 'age' => 30], ['name' => 'Ravi', 'age' => 34]],
        ])
            ->assertConflict()
            ->assertExactJson(['error' => [
                'status' => 409,
                'code' => 'conflict',
                'message' => 'Not enough Tatkal seats left for 2 passenger(s).',
            ]]);

        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_store_validates_passengers_and_journey(): void
    {
        $user = User::factory()->create();

        $this->book($user, [
            'journey_id' => 999,
            'passengers' => [
                ['name' => '', 'age' => 3, 'berth_preference' => 'XX'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error.status', 422)
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonPath('error.fields.journey_id.0', 'There is no journey with this id.')
            ->assertJsonPath('error.fields', fn (array $fields) => str_contains($fields['passengers.0.name'][0], 'passenger #1 name'))
            ->assertJsonPath('error.fields', fn (array $fields) => str_contains($fields['passengers.0.age'][0], 'Children under 5'))
            ->assertJsonValidationErrors(['passengers.0.berth_preference'], 'error.fields');
    }

    public function test_store_rejects_more_than_four_passengers_or_none(): void
    {
        $journey = $this->makeJourney();
        $user = User::factory()->create();
        $five = array_fill(0, 5, ['name' => 'Asha', 'age' => 30]);

        $this->book($user, ['journey_id' => $journey->id, 'passengers' => $five])
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.passengers.0', 'A Tatkal ticket can have at most 4 passengers.');

        $this->book($user, ['journey_id' => $journey->id, 'passengers' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['passengers'], 'error.fields');
    }

    public function test_store_needs_a_login_and_answers_in_the_error_format(): void
    {
        $this->postJson('/api/v1/bookings', [])
            ->assertUnauthorized()
            ->assertJsonPath('error.status', 401)
            ->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_bookings_index_lists_only_my_bookings_newest_first(): void
    {
        $journey = $this->makeJourney();
        $asha = User::factory()->create();
        $ravi = User::factory()->create();
        $this->makeBooking($asha, $journey, '1111111111');
        $this->makeBooking($ravi, $journey, '2222222222');
        $this->makeBooking($asha, $journey, '3333333333');

        $this->actingAs($asha)->getJson('/api/v1/bookings')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.pnr', '3333333333')
            ->assertJsonPath('data.1.pnr', '1111111111')
            ->assertJsonPath('data.0.journey.train.number', '12001')
            ->assertJsonPath('data.0.journey.train.name', 'Express 1')
            ->assertJsonPath('data.0.journey.date', '2026-12-07')
            ->assertJsonPath('data.0.passenger_count', 0)
            ->assertJsonMissingPath('data.0.passengers')
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.next_cursor', null)
            ->assertJsonPath('meta.prev_cursor', null)
            ->assertJsonMissingPath('meta.total');
    }

    public function test_bookings_index_walks_pages_with_a_cursor_without_skipping_new_bookings(): void
    {
        $journey = $this->makeJourney();
        $asha = User::factory()->create();
        foreach (['1111111111', '2222222222', '3333333333'] as $pnr) {
            $this->makeBooking($asha, $journey, $pnr);
        }

        $firstPage = $this->actingAs($asha)->getJson('/api/v1/bookings?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.pnr', '3333333333')
            ->assertJsonPath('data.1.pnr', '2222222222');

        $nextCursor = $firstPage->json('meta.next_cursor');
        $this->assertNotNull($nextCursor);
        $this->assertStringContainsString('per_page=2', $firstPage->json('links.next'));

        // a booking made while the user reads page 1 must not push an old row onto page 2 twice
        $this->makeBooking($asha, $journey, '4444444444');

        $this->actingAs($asha)->getJson('/api/v1/bookings?per_page=2&cursor='.$nextCursor)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pnr', '1111111111')
            ->assertJsonPath('meta.next_cursor', null);
    }

    public function test_bookings_index_filters_by_status_and_journey(): void
    {
        $journey = $this->makeJourney();
        $otherJourney = Journey::create([
            'train_id' => $journey->train_id,
            'journey_date' => '2026-12-08',
            'tatkal_opens_at' => '2026-12-07 10:00:00',
        ]);
        $asha = User::factory()->create();
        $this->makeBooking($asha, $journey, '1111111111');
        $this->makeBooking($asha, $journey, '2222222222')->update(['status' => 'CANCELLED']);
        $this->makeBooking($asha, $otherJourney, '3333333333');

        $this->actingAs($asha)->getJson('/api/v1/bookings?status=CANCELLED')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pnr', '2222222222');

        $this->actingAs($asha)->getJson('/api/v1/bookings?status=CONFIRMED&journey_id='.$journey->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pnr', '1111111111');
    }

    public function test_bookings_index_rejects_bad_filter_and_paging_values(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson('/api/v1/bookings?status=PENDING&journey_id=abc&per_page=500')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonValidationErrors(['status', 'journey_id', 'per_page'], 'error.fields')
            ->assertJsonPath('error.fields.status.0', 'The status must be one of: CONFIRMED, CANCELLED.');
    }

    public function test_bookings_index_needs_a_login(): void
    {
        $this->getJson('/api/v1/bookings')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_show_returns_the_ticket_with_passengers_and_berths(): void
    {
        $journey = $this->makeJourney();
        $user = User::factory()->create();
        $booking = $this->makeBooking($user, $journey, '1111111111');
        $seat = $this->makeSeat($journey, 7, $booking);
        Passenger::create(['booking_id' => $booking->id, 'name' => 'Asha', 'age' => 30, 'seat_id' => $seat->id]);

        $this->actingAs($user)->getJson('/api/v1/bookings/1111111111')
            ->assertOk()
            ->assertJsonPath('data.pnr', '1111111111')
            ->assertJsonPath('data.status', 'CONFIRMED')
            ->assertJsonPath('data.fare_paise', 150000)
            ->assertJsonPath('data.journey.train.name', 'Express 1')
            ->assertJsonPath('data.passengers.0.name', 'Asha')
            ->assertJsonPath('data.passengers.0.berth', 'S1-7')
            ->assertJsonPath('data.passengers.0.berth_type', 'LB');
    }

    public function test_show_unknown_pnr_is_404_in_the_error_format(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/v1/bookings/9999999999')
            ->assertNotFound()
            ->assertExactJson(['error' => [
                'status' => 404,
                'code' => 'not_found',
                'message' => 'Booking not found.',
            ]]);
    }

    public function test_cancel_cancels_and_frees_the_berth(): void
    {
        $journey = $this->makeJourney();
        $user = User::factory()->create();
        $booking = $this->makeBooking($user, $journey, '1111111111');
        $seat = $this->makeSeat($journey, 1, $booking);
        $booking->seats()->attach($seat->id);
        Passenger::create(['booking_id' => $booking->id, 'name' => 'Asha', 'age' => 30, 'seat_id' => $seat->id]);

        $this->actingAs($user)->postJson('/api/v1/bookings/1111111111/cancel')
            ->assertOk()
            ->assertJsonPath('data.pnr', '1111111111')
            ->assertJsonPath('data.status', 'CANCELLED');

        $this->assertSame('CANCELLED', $booking->fresh()->status);
        $this->assertSame('AVAILABLE', $seat->fresh()->status);

        $this->actingAs($user)->postJson('/api/v1/bookings/1111111111/cancel')
            ->assertConflict()
            ->assertJsonPath('error.code', 'conflict')
            ->assertJsonPath('error.message', 'Booking 1111111111 is already cancelled.');
    }

    public function test_cancelling_an_unknown_pnr_is_not_found(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/bookings/9999999999/cancel')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
    }

    public function test_show_someone_elses_booking_is_404_like_an_unknown_pnr(): void
    {
        $journey = $this->makeJourney();
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $this->makeBooking($owner, $journey, '1111111111');

        // 404, not 403: a stranger must not learn that this PNR exists.
        $this->actingAs($stranger)->getJson('/api/v1/bookings/1111111111')
            ->assertNotFound()
            ->assertExactJson(['error' => [
                'status' => 404,
                'code' => 'not_found',
                'message' => 'Booking not found.',
            ]]);
    }

    public function test_cancel_someone_elses_booking_is_404_and_changes_nothing(): void
    {
        $journey = $this->makeJourney();
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $booking = $this->makeBooking($owner, $journey, '1111111111');
        $seat = $this->makeSeat($journey, 1, $booking);

        $this->actingAs($stranger)->postJson('/api/v1/bookings/1111111111/cancel')
            ->assertNotFound()
            ->assertExactJson(['error' => [
                'status' => 404,
                'code' => 'not_found',
                'message' => 'Booking not found.',
            ]]);

        $this->assertSame('CONFIRMED', $booking->fresh()->status);
        $this->assertSame('BOOKED', $seat->fresh()->status);
    }

    public function test_cancel_someone_elses_cancelled_booking_is_still_404_not_409(): void
    {
        $journey = $this->makeJourney();
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $booking = $this->makeBooking($owner, $journey, '1111111111');
        $booking->update(['status' => 'CANCELLED']);

        // A 409 "already cancelled" would leak the ticket's state to a stranger.
        $this->actingAs($stranger)->postJson('/api/v1/bookings/1111111111/cancel')
            ->assertNotFound()
            ->assertJsonPath('error.message', 'Booking not found.');
    }

    public function test_store_is_rate_limited_per_user_with_429(): void
    {
        config(['tatkal.booking_rate_limit_per_minute' => 2]);
        $journey = $this->makeJourney();
        $asha = User::factory()->create();
        $ravi = User::factory()->create();
        $body = ['journey_id' => $journey->id, 'passengers' => [['name' => 'Asha', 'age' => 30]]];

        // No seats were made, so these are 409s, but they still count as attempts.
        $this->book($asha, $body)->assertConflict();
        $this->book($asha, $body)->assertConflict();

        $this->book($asha, $body)
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Limit', 2)
            ->assertJsonPath('error.status', 429)
            ->assertJsonPath('error.code', 'too_many_requests')
            ->assertJsonPath('error.message', fn (string $message) => str_starts_with($message, 'Too many booking attempts.'));

        // The limit is per user: Ravi is not blocked by Asha's attempts.
        $this->book($ravi, $body)->assertConflict();
    }

    public function test_store_rate_limit_can_be_switched_off_for_load_tests(): void
    {
        config(['tatkal.booking_rate_limit_per_minute' => 0]);
        $journey = $this->makeJourney();
        $user = User::factory()->create();
        $body = ['journey_id' => $journey->id, 'passengers' => [['name' => 'Asha', 'age' => 30]]];

        for ($attempt = 1; $attempt <= 15; $attempt++) {
            $this->book($user, $body)->assertConflict();
        }
    }

    public function test_old_unversioned_routes_are_gone(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/bookings')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');

        $this->actingAs($user)->patchJson('/api/v1/bookings/1111111111/cancel')
            ->assertMethodNotAllowed()
            ->assertJsonPath('error.code', 'method_not_allowed');
    }

    /**
     * POST /api/v1/bookings as a fresh booking attempt: a new Idempotency-Key every call.
     *
     * @param  array<string, mixed>  $body
     */
    private function book(User $user, array $body): TestResponse
    {
        return $this->actingAs($user)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/bookings', $body);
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

    private function makeSeat(Journey $journey, int $berth, ?Booking $booking = null): Seat
    {
        return Seat::create([
            'journey_id' => $journey->id,
            'coach' => 'S1',
            'berth' => $berth,
            'berth_type' => 'LB',
            'quota' => 'TQ',
            'status' => $booking ? 'BOOKED' : 'AVAILABLE',
            'booking_id' => $booking?->id,
        ]);
    }

    private function makeBooking(User $user, Journey $journey, string $pnr): Booking
    {
        return Booking::create([
            'pnr' => $pnr,
            'user_id' => $user->id,
            'journey_id' => $journey->id,
            'status' => 'CONFIRMED',
            'fare_paise' => 150000,
        ]);
    }
}
