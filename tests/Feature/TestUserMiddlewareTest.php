<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TestUserMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    public function test_x_test_user_logs_in_that_user_in_local(): void
    {
        $this->app['env'] = 'local';
        $user = User::factory()->create();

        $this->getJson('/api/v1/user', ['X-Test-User' => (string) $user->id])
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);
    }

    public function test_x_test_user_is_ignored_outside_local(): void
    {
        $this->app['env'] = 'production';
        $user = User::factory()->create();

        $this->getJson('/api/v1/user', ['X-Test-User' => (string) $user->id])
            ->assertUnauthorized();
    }

    public function test_unknown_or_invalid_test_user_is_not_logged_in(): void
    {
        $this->app['env'] = 'local';

        $this->getJson('/api/v1/user', ['X-Test-User' => '999999'])->assertUnauthorized();
        $this->getJson('/api/v1/user', ['X-Test-User' => 'abc'])->assertUnauthorized();
    }
}
