<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Journey;
use App\Models\Passenger;
use App\Models\Seat;
use App\Models\Train;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        $response = $this->actingAs($user)->postJson('/api/v1/bookings', [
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

        $this->actingAs($user)->postJson('/api/v1/bookings', [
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

        $this->actingAs($user)->postJson('/api/v1/bookings', [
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

        $this->actingAs($user)->postJson('/api/v1/bookings', ['journey_id' => $journey->id, 'passengers' => $five])
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.passengers.0', 'A Tatkal ticket can have at most 4 passengers.');

        $this->actingAs($user)->postJson('/api/v1/bookings', ['journey_id' => $journey->id, 'passengers' => []])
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
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 1);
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
