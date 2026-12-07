<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Tests\TestCase;

class TimeTest extends TestCase
{
    public function test_time_returns_the_server_clock_without_a_token(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06 04:30:00', 'UTC'));

        $this->getJson('/api/v1/time')
            ->assertOk()
            ->assertExactJson(['data' => [
                'epoch_ms' => 1796531400000,
                'utc' => '2026-12-06T04:30:00+00:00',
                'ist' => '2026-12-06T10:00:00+05:30',
            ]]);

        Carbon::setTestNow();
    }
}
