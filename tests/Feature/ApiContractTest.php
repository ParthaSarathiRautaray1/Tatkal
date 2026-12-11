<?php

namespace Tests\Feature;

use App\Models\Journey;
use App\Models\Seat;
use App\Models\Train;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The API contract (API.md) as tests: the exact JSON shape of every success,
 * one error shape for every failure, and a login on every protected endpoint.
 *
 * Shapes are checked with exact keys, so a field added to a Resource by accident
 * (or one that goes missing) fails here before the frontend or k6 notices.
 */
class ApiContractTest extends TestCase
{
    use RefreshDatabase;

    private const TRAIN = ['number', 'name'];

    private const JOURNEY = ['id', 'date', 'tatkal_opens_at', 'train' => self::TRAIN];

    private const PASSENGER = ['name', 'age', 'berth', 'berth_type'];

    /** A single ticket: GET /bookings/{pnr}, POST /bookings, POST /bookings/{pnr}/cancel. */
    private const BOOKING = ['pnr', 'status', 'fare_paise', 'booked_at', 'journey' => self::JOURNEY, 'passengers' => ['*' => self::PASSENGER]];

    /** A row of GET /bookings: a passenger count instead of the passenger list. */
    private const BOOKING_ROW = ['pnr', 'status', 'fare_paise', 'booked_at', 'journey' => self::JOURNEY, 'passenger_count'];

    private const USER = ['id', 'name', 'email'];

    private const PAGE_LINKS = ['first', 'last', 'prev', 'next'];

    private const PAGE_META = ['current_page', 'from', 'last_page', 'links', 'path', 'per_page', 'to', 'total'];

    private const CURSOR_META = ['path', 'per_page', 'next_cursor', 'prev_cursor'];

    public function test_auth_endpoints_answer_in_the_documented_shape(): void
    {
        $register = $this->postJson('/api/v1/register', [
            'name' => 'Asha',
            'email' => 'asha@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertCreated();
        $this->assertShape(['data' => ['user' => self::USER, 'token']], $register);

        $login = $this->postJson('/api/v1/login', ['email' => 'asha@example.com', 'password' => 'secret123'])->assertOk();
        $this->assertShape(['data' => ['user' => self::USER, 'token']], $login);

        $token = $login->json('data.token');
        $this->assertShape(['data' => self::USER], $this->withToken($token)->getJson('/api/v1/user')->assertOk());
        $this->assertShape(['data' => ['message']], $this->withToken($token)->postJson('/api/v1/logout')->assertOk());
    }

    public function test_time_answers_in_the_documented_shape(): void
    {
        $this->assertShape(['data' => ['epoch_ms', 'utc', 'ist']], $this->getJson('/api/v1/time')->assertOk());
    }

    public function test_journey_endpoints_answer_in_the_documented_shape(): void
    {
        $journey = $this->makeJourney();
        $this->makeSeat($journey, 1);
        $user = User::factory()->create();

        $this->assertShape(
            ['data' => ['*' => self::JOURNEY], 'links' => self::PAGE_LINKS, 'meta' => self::PAGE_META],
            $this->actingAs($user)->getJson('/api/v1/journeys?date=2026-12-07')->assertOk(),
        );

        $this->assertShape(
            ['data' => ['journey_id', 'tatkal_available']],
            $this->actingAs($user)->getJson("/api/v1/journeys/{$journey->id}/availability")->assertOk(),
        );
    }

    public function test_booking_endpoints_answer_in_the_documented_shape(): void
    {
        $journey = $this->makeJourney();
        $this->makeSeat($journey, 1);
        $user = User::factory()->create();

        $created = $this->actingAs($user)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/bookings', ['journey_id' => $journey->id, 'passengers' => [['name' => 'Asha', 'age' => 30]]])
            ->assertCreated();
        $this->assertShape(['data' => self::BOOKING], $created);
        $pnr = $created->json('data.pnr');

        $this->assertShape(
            ['data' => ['*' => self::BOOKING_ROW], 'links' => self::PAGE_LINKS, 'meta' => self::CURSOR_META],
            $this->actingAs($user)->getJson('/api/v1/bookings')->assertOk(),
        );

        $this->assertShape(['data' => self::BOOKING], $this->actingAs($user)->getJson("/api/v1/bookings/{$pnr}")->assertOk());
        $this->assertShape(['data' => self::BOOKING], $this->actingAs($user)->postJson("/api/v1/bookings/{$pnr}/cancel")->assertOk());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function protectedEndpoints(): array
    {
        return [
            'current user' => ['GET', '/api/v1/user'],
            'logout' => ['POST', '/api/v1/logout'],
            'journeys' => ['GET', '/api/v1/journeys'],
            'availability' => ['GET', '/api/v1/journeys/1/availability'],
            'audit' => ['GET', '/api/v1/journeys/1/audit'],
            'my bookings' => ['GET', '/api/v1/bookings'],
            'book' => ['POST', '/api/v1/bookings'],
            'show ticket' => ['GET', '/api/v1/bookings/1111111111'],
            'cancel' => ['POST', '/api/v1/bookings/1111111111/cancel'],
        ];
    }

    #[DataProvider('protectedEndpoints')]
    public function test_protected_endpoints_need_a_login(string $method, string $uri): void
    {
        $response = $this->json($method, $uri)
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');

        $this->assertShape(['error' => ['status', 'code', 'message']], $response);
    }

    public function test_every_kind_of_failure_has_the_same_error_shape(): void
    {
        $journey = $this->makeJourney();
        $user = User::factory()->create();
        $error = ['error' => ['status', 'code', 'message']];
        $validationError = ['error' => ['status', 'code', 'message', 'fields']];

        // 400: POST /bookings without an Idempotency-Key
        $this->assertShape($error, $this->actingAs($user)->postJson('/api/v1/bookings', [])->assertBadRequest());

        // 404: unknown URL, unknown journey, unknown PNR
        $this->assertShape($error, $this->actingAs($user)->getJson('/api/v1/nowhere')->assertNotFound());
        $this->assertShape($error, $this->actingAs($user)->getJson('/api/v1/journeys/999/audit')->assertNotFound());
        $this->assertShape($error, $this->actingAs($user)->getJson('/api/v1/bookings/9999999999')->assertNotFound());

        // 405: a method the route does not take
        $this->assertShape($error, $this->actingAs($user)->deleteJson('/api/v1/bookings')->assertMethodNotAllowed());

        // 409: sold out (the journey has no seats)
        $this->assertShape($error, $this->actingAs($user)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/bookings', ['journey_id' => $journey->id, 'passengers' => [['name' => 'Asha', 'age' => 30]]])
            ->assertConflict());

        // 422: validation, the only error with "fields"
        $this->assertShape($validationError, $this->actingAs($user)->getJson('/api/v1/journeys?date=tomorrow')->assertUnprocessable());

        // 429: rate limited
        config(['tatkal.auth_rate_limit_per_minute' => 1]);
        $this->postJson('/api/v1/login', ['email' => 'x@example.com', 'password' => 'wrong']);
        $this->assertShape($error, $this->postJson('/api/v1/login', ['email' => 'x@example.com', 'password' => 'wrong'])->assertTooManyRequests());
    }

    public function test_an_unexpected_error_is_a_500_that_hides_the_details(): void
    {
        config(['app.debug' => false]);
        Route::middleware('api')->get('/api/v1/test-crash', fn () => throw new RuntimeException('SQLSTATE: password=hunter2'));

        $this->getJson('/api/v1/test-crash')
            ->assertInternalServerError()
            ->assertExactJson(['error' => [
                'status' => 500,
                'code' => 'server_error',
                'message' => 'Something went wrong on our side.',
            ]]);
    }

    /**
     * Like assertJsonStructure, but the keys must match exactly: nothing missing, nothing extra.
     * A list of names is a set of keys; "name => [...]" nests; "* => [...]" applies to every item.
     *
     * @param  array<int|string, mixed>  $shape
     */
    private function assertShape(array $shape, TestResponse|array $actual, string $path = '$'): void
    {
        $json = $actual instanceof TestResponse ? $actual->json() : $actual;

        if (array_key_exists('*', $shape)) {
            $this->assertIsArray($json, "{$path} should be a list");
            $this->assertNotEmpty($json, "{$path} is empty, so its items cannot be checked");
            foreach ($json as $index => $item) {
                $this->assertShape($shape['*'], $item, "{$path}[{$index}]");
            }

            return;
        }

        $expectedKeys = array_map(
            fn (int|string $key, mixed $value): string => is_int($key) ? $value : $key,
            array_keys($shape),
            $shape,
        );
        $actualKeys = array_keys($json ?? []);
        sort($expectedKeys);
        sort($actualKeys);
        $this->assertSame($expectedKeys, $actualKeys, "Keys of {$path} do not match the contract");

        foreach ($shape as $key => $nested) {
            if (is_string($key)) {
                $this->assertShape($nested, $json[$key], "{$path}.{$key}");
            }
        }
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

    private function makeSeat(Journey $journey, int $berth): Seat
    {
        return Seat::create([
            'journey_id' => $journey->id,
            'coach' => 'S1',
            'berth' => $berth,
            'berth_type' => 'LB',
            'quota' => 'TQ',
            'status' => 'AVAILABLE',
        ]);
    }
}
