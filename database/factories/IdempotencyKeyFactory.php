<?php

namespace Database\Factories;

use App\Models\IdempotencyKey;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<IdempotencyKey>
 */
class IdempotencyKeyFactory extends Factory
{
    /**
     * A key whose first request is still running (no response saved yet).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'key' => fake()->uuid(),
            'request_hash' => hash('sha256', fake()->sentence()),
            'status' => IdempotencyKey::PROCESSING,
            'response_code' => null,
            'response_body' => null,
            'expires_at' => now()->addDay(),
        ];
    }

    /**
     * A key whose first request finished and whose response is saved.
     */
    public function completed(int $responseCode = 201, string $responseBody = '{"data":{}}'): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => IdempotencyKey::COMPLETED,
            'response_code' => $responseCode,
            'response_body' => $responseBody,
        ]);
    }

    /**
     * A key older than its time to live, ready to be pruned.
     */
    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'expires_at' => now()->subMinute(),
        ]);
    }
}
