<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Journey;
use App\Models\Passenger;
use App\Models\Seat;
use App\Models\Train;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class JourneyAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_passes_when_each_confirmed_booking_has_its_own_berth(): void
    {
        $train = Train::create(['train_no' => '12001', 'name' => 'Express 1']);
        $journey = Journey::create([
            'train_id' => $train->id,
            'journey_date' => '2026-12-07',
            'tatkal_opens_at' => '2026-12-06 10:00:00',
        ]);
        $firstSeat = $this->makeSeat($journey, 1, 'BOOKED');
        $secondSeat = $this->makeSeat($journey, 2, 'BOOKED');

        $this->book(User::factory()->create(), $journey, $firstSeat, '1111111111');
        $this->book(User::factory()->create(), $journey, $secondSeat, '2222222222');

        $this->actingAs(User::factory()->create())
            ->getJson("/api/v1/journeys/{$journey->id}/audit")
            ->assertOk()
            ->assertJsonPath('data.summary.confirmed_bookings', 2)
            ->assertJsonPath('data.summary.berths_sold', 2)
            ->assertJsonPath('data.summary.berths_sold_twice', 0)
            ->assertJsonPath('data.summary.passengers_without_own_berth', 0)
            ->assertJsonPath('data.summary.berths_lost', 0);
    }

    public function test_audit_shows_a_berth_that_is_booked_but_held_by_no_confirmed_ticket(): void
    {
        $train = Train::create(['train_no' => '12001', 'name' => 'Express 1']);
        $journey = Journey::create([
            'train_id' => $train->id,
            'journey_date' => '2026-12-07',
            'tatkal_opens_at' => '2026-12-06 10:00:00',
        ]);
        $this->makeSeat($journey, 1, 'BOOKED');

        $this->actingAs(User::factory()->create())
            ->getJson("/api/v1/journeys/{$journey->id}/audit")
            ->assertOk()
            ->assertJsonPath('data.summary.berths_sold', 0)
            ->assertJsonPath('data.summary.berths_lost', 1);
    }

    public function test_audit_shows_a_berth_sold_to_two_bookings(): void
    {
        $train = Train::create(['train_no' => '12001', 'name' => 'Express 1']);
        $journey = Journey::create([
            'train_id' => $train->id,
            'journey_date' => '2026-12-07',
            'tatkal_opens_at' => '2026-12-06 10:00:00',
        ]);
        $raceBerth = $this->makeSeat($journey, 1, 'BOOKED');
        $cleanBerth = $this->makeSeat($journey, 2, 'BOOKED');
        $this->makeSeat($journey, 3, 'AVAILABLE');

        // The database refuses this since 03.3, so drop the rule to rebuild the old Run B data.
        Schema::table('booking_seats', fn (Blueprint $table) => $table->dropUnique(['seat_id']));

        // The Run B race: two people get berth S1-1, one gets S1-2.
        $asha = User::factory()->create(['name' => 'Asha']);
        $ravi = User::factory()->create(['name' => 'Ravi']);
        $this->book($asha, $journey, $raceBerth, '1111111111');
        $this->book($ravi, $journey, $raceBerth, '2222222222');
        $this->book($ravi, $journey, $cleanBerth, '3333333333');

        $response = $this->actingAs($asha)->getJson("/api/v1/journeys/{$journey->id}/audit");

        $response->assertOk()
            ->assertJsonPath('data.train', '12001 Express 1')
            ->assertJsonPath('data.summary.tq_berths', 3)
            ->assertJsonPath('data.summary.available', 1)
            ->assertJsonPath('data.summary.confirmed_bookings', 3)
            ->assertJsonPath('data.summary.berths_sold', 2)
            ->assertJsonPath('data.summary.berths_sold_twice', 1)
            ->assertJsonPath('data.summary.worst_times_sold', 2)
            ->assertJsonPath('data.summary.passengers_without_own_berth', 1)
            ->assertJsonPath('data.berths.0.berth', 'S1-1')
            ->assertJsonPath('data.berths.0.times_sold', 2)
            ->assertJsonPath('data.berths.0.bookings.0.pnr', '1111111111')
            ->assertJsonPath('data.berths.0.bookings.1.user', 'Ravi')
            ->assertJsonPath('data.berths.1.times_sold', 1)
            ->assertJsonPath('data.berths.2.times_sold', 0);
    }

    public function test_audit_needs_a_login(): void
    {
        $this->getJson('/api/v1/journeys/1/audit')->assertUnauthorized();
    }

    private function makeSeat(Journey $journey, int $berth, string $status): Seat
    {
        return Seat::create([
            'journey_id' => $journey->id,
            'coach' => 'S1',
            'berth' => $berth,
            'berth_type' => 'LB',
            'quota' => 'TQ',
            'status' => $status,
        ]);
    }

    private function book(User $user, Journey $journey, Seat $seat, string $pnr): void
    {
        $booking = Booking::create([
            'pnr' => $pnr,
            'user_id' => $user->id,
            'journey_id' => $journey->id,
            'status' => 'CONFIRMED',
            'fare_paise' => 150000,
        ]);
        $booking->seats()->attach($seat->id);
        Passenger::create(['booking_id' => $booking->id, 'name' => $user->name, 'age' => 30, 'seat_id' => $seat->id]);
    }
}
