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
            ->assertExactJson([
                'data' => [[
                    'id' => $journey->id,
                    'date' => '2026-12-08',
                    'tatkal_opens_at' => '2026-12-07T10:00:00+00:00',
                    'train' => ['number' => '12001', 'name' => 'Express 1'],
                ]],
                'links' => [
                    'first' => url('/api/v1/journeys?date=2026-12-08&page=1'),
                    'last' => url('/api/v1/journeys?date=2026-12-08&page=1'),
                    'prev' => null,
                    'next' => null,
                ],
                'meta' => [
                    'current_page' => 1,
                    'from' => 1,
                    'last_page' => 1,
                    'links' => [
                        ['url' => null, 'label' => '&laquo; Previous', 'page' => null, 'active' => false],
                        ['url' => url('/api/v1/journeys?date=2026-12-08&page=1'), 'label' => '1', 'page' => 1, 'active' => true],
                        ['url' => null, 'label' => 'Next &raquo;', 'page' => null, 'active' => false],
                    ],
                    'path' => url('/api/v1/journeys'),
                    'per_page' => 20,
                    'to' => 1,
                    'total' => 1,
                ],
            ]);
    }

    public function test_index_pages_through_journeys_in_train_order_keeping_the_filters(): void
    {
        foreach (['12003', '12001', '12002'] as $trainNo) {
            $this->makeJourney('2026-12-08', $trainNo);
        }
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/v1/journeys?date=2026-12-08&per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.train.number', '12003')
            ->assertJsonPath('data.1.train.number', '12001')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('links.next', url('/api/v1/journeys?date=2026-12-08&per_page=2&page=2'));

        $this->actingAs($user)->getJson('/api/v1/journeys?date=2026-12-08&per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.train.number', '12002')
            ->assertJsonPath('links.next', null);
    }

    public function test_index_defaults_to_20_a_page(): void
    {
        foreach (range(1, 21) as $n) {
            $this->makeJourney('2026-12-08', (string) (12000 + $n));
        }

        $this->actingAs(User::factory()->create())->getJson('/api/v1/journeys?date=2026-12-08')
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 21);
    }

    public function test_index_filters_by_train_number_and_by_search_text(): void
    {
        $this->makeJourney('2026-12-08', '12001', 'Rajdhani Express');
        $this->makeJourney('2026-12-08', '12002', 'Shatabdi');
        $this->makeJourney('2026-12-08', '22001', 'Duronto');
        $this->makeJourney('2026-12-09', '12003', 'Rajdhani Mail');
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/v1/journeys?date=2026-12-08&train_no=12002')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.train.name', 'Shatabdi');

        // name contains "rajdhani", on this date only
        $this->actingAs($user)->getJson('/api/v1/journeys?date=2026-12-08&q=rajdhani')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.train.number', '12001');

        // number starts with "120": the OR must not leak journeys of other dates
        $this->actingAs($user)->getJson('/api/v1/journeys?date=2026-12-08&q=120')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_index_rejects_bad_paging_and_filter_values(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson('/api/v1/journeys?per_page=51&page=0&train_no=12A01')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonValidationErrors(['per_page', 'page', 'train_no'], 'error.fields')
            ->assertJsonPath('error.fields.train_no.0', 'The train number must be 5 digits, like 12001.');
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
        // a free general-quota berth is not a Tatkal berth
        Seat::create(['journey_id' => $journey->id, 'coach' => 'S1', 'berth' => 3, 'berth_type' => 'UB', 'quota' => 'GN', 'status' => 'AVAILABLE']);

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

    private function makeJourney(string $date, string $trainNo = '12001', string $name = 'Express 1'): Journey
    {
        $train = Train::firstOrCreate(['train_no' => $trainNo], ['name' => $name]);

        return Journey::create([
            'train_id' => $train->id,
            'journey_date' => $date,
            'tatkal_opens_at' => date('Y-m-d', strtotime($date.' -1 day')).' 10:00:00',
        ]);
    }
}
