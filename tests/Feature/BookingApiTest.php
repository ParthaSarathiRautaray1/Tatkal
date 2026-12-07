<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Journey;
use App\Models\Seat;
use App\Models\Train;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookingApiTest extends TestCase
{
    use RefreshDatabase;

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
            ->assertJsonPath('data.0.train', '12001 Express 1')
            ->assertJsonPath('data.0.date', '2026-12-07')
            ->assertJsonPath('total', 2);
    }

    public function test_patch_with_cancelled_status_cancels_and_frees_the_berth(): void
    {
        $journey = $this->makeJourney();
        $user = User::factory()->create();
        $booking = $this->makeBooking($user, $journey, '1111111111');
        $seat = Seat::create([
            'journey_id' => $journey->id,
            'coach' => 'S1',
            'berth' => 1,
            'berth_type' => 'LB',
            'quota' => 'TQ',
            'status' => 'BOOKED',
            'booking_id' => $booking->id,
        ]);

        $this->actingAs($user)->patchJson('/api/v1/bookings/1111111111', ['status' => 'CANCELLED'])
            ->assertOk()
            ->assertJsonPath('status', 'CANCELLED');

        $this->assertSame('CANCELLED', $booking->fresh()->status);
        $this->assertSame('AVAILABLE', $seat->fresh()->status);

        $this->actingAs($user)->patchJson('/api/v1/bookings/1111111111', ['status' => 'CANCELLED'])
            ->assertConflict();
    }

    public function test_patch_rejects_a_status_other_than_cancelled(): void
    {
        $user = User::factory()->create();
        $this->makeBooking($user, $this->makeJourney(), '1111111111');

        $this->actingAs($user)->patchJson('/api/v1/bookings/1111111111', ['status' => 'CONFIRMED'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    }

    public function test_old_unversioned_routes_are_gone(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/bookings')->assertNotFound();
        $this->actingAs($user)->patchJson('/api/v1/bookings/1111111111/cancel')->assertNotFound();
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
