<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_can_register_and_gets_a_token(): void
    {
        $response = $this->postJson('/api/v1/register', [
            'name' => 'Asha',
            'email' => 'asha@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.user.email', 'asha@example.com')
            ->assertJsonStructure(['data' => ['user' => ['id', 'name', 'email'], 'token']]);

        $this->assertDatabaseHas('users', ['email' => 'asha@example.com']);
    }

    public function test_register_rejects_a_duplicate_email(): void
    {
        User::factory()->create(['email' => 'asha@example.com']);

        $this->postJson('/api/v1/register', [
            'name' => 'Asha',
            'email' => 'asha@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertUnprocessable()->assertJsonValidationErrors('email', 'error.fields');
    }

    public function test_register_validates_every_field(): void
    {
        $this->postJson('/api/v1/register', [
            'name' => '',
            'email' => 'not-an-email',
            'password' => 'short',
            'password_confirmation' => 'different',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonValidationErrors(['name', 'email', 'password'], 'error.fields');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_login_needs_an_email_and_a_password(): void
    {
        $this->postJson('/api/v1/login', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password'], 'error.fields');
    }

    public function test_a_logged_out_token_no_longer_works(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('web')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/logout')->assertOk();
        $this->app['auth']->forgetGuards(); // a fresh request, as the next HTTP call would be

        $this->withToken($token)->getJson('/api/v1/user')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_a_user_can_log_in_and_use_the_token(): void
    {
        User::factory()->create(['email' => 'asha@example.com', 'password' => 'secret123']);

        $token = $this->postJson('/api/v1/login', [
            'email' => 'asha@example.com',
            'password' => 'secret123',
        ])->assertOk()->json('data.token');

        $this->withToken($token)->getJson('/api/v1/user')
            ->assertOk()
            ->assertJsonPath('data.email', 'asha@example.com');
    }

    public function test_login_fails_with_a_wrong_password(): void
    {
        User::factory()->create(['email' => 'asha@example.com', 'password' => 'secret123']);

        $this->postJson('/api/v1/login', [
            'email' => 'asha@example.com',
            'password' => 'wrong-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email', 'error.fields');
    }

    public function test_login_is_throttled_after_too_many_attempts(): void
    {
        config(['tatkal.auth_rate_limit_per_minute' => 2]);
        User::factory()->create(['email' => 'asha@example.com', 'password' => 'secret123']);
        $wrong = ['email' => 'asha@example.com', 'password' => 'wrong-password'];

        $this->postJson('/api/v1/login', $wrong)->assertUnprocessable();
        $this->postJson('/api/v1/login', $wrong)->assertUnprocessable();

        // Even the right password is refused until the minute is up.
        $this->postJson('/api/v1/login', ['email' => 'asha@example.com', 'password' => 'secret123'])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertJsonPath('error.status', 429)
            ->assertJsonPath('error.code', 'too_many_requests')
            ->assertJsonPath('error.message', fn (string $message) => str_starts_with($message, 'Too many attempts.'));

        // Another email is counted separately.
        $this->postJson('/api/v1/login', ['email' => 'ravi@example.com', 'password' => 'x'])->assertUnprocessable();
    }

    public function test_logout_deletes_the_token(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('web')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/logout')->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
