<?php

namespace Tests\Feature;

use App\Models\Journey;
use App\Models\Seat;
use App\Models\Train;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JourneyApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_lists_journeys_on_the_given_date(): void
    {
        $journey = $this->makeJourney('2026-12-08');
        $this->makeJourney('2026-12-09');

        $this->actingAs(User::factory()->create())->getJson('/api/v1/journeys?date=2026-12-08')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertExactJson(['data' => [[
                'id' => $journey->id,
                'date' => '2026-12-08',
                'tatkal_opens_at' => '2026-12-07T10:00:00+00:00',
                'train' => ['number' => '12001', 'name' => 'Express 1'],
            ]]]);
    }

    public function test_index_rejects_a_badly_formatted_date(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/v1/journeys?date=08-12-2026')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonPath('error.fields.date.0', 'The date must look like 2026-12-08 (YYYY-MM-DD).');
    }

    public function test_availability_counts_free_tatkal_berths(): void
    {
        $journey = $this->makeJourney('2026-12-08');
        Seat::create(['journey_id' => $journey->id, 'coach' => 'S1', 'berth' => 1, 'berth_type' => 'LB', 'quota' => 'TQ', 'status' => 'AVAILABLE']);
        Seat::create(['journey_id' => $journey->id, 'coach' => 'S1', 'berth' => 2, 'berth_type' => 'MB', 'quota' => 'TQ', 'status' => 'BOOKED']);

        $this->actingAs(User::factory()->create())->getJson("/api/v1/journeys/{$journey->id}/availability")
            ->assertOk()
            ->assertExactJson(['data' => ['journey_id' => $journey->id, 'tatkal_available' => 1]]);
    }

    public function test_availability_of_an_unknown_journey_is_404(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/v1/journeys/999/availability')
            ->assertNotFound()
            ->assertJsonPath('error.message', 'Journey not found.');

        $this->actingAs($user)->getJson('/api/v1/journeys/abc/availability')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
    }

    private function makeJourney(string $date): Journey
    {
        $train = Train::firstOrCreate(['train_no' => '12001'], ['name' => 'Express 1']);

        return Journey::create([
            'train_id' => $train->id,
            'journey_date' => $date,
            'tatkal_opens_at' => date('Y-m-d', strtotime($date.' -1 day')).' 10:00:00',
        ]);
    }
}
