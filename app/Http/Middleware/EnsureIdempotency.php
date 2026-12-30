<?php

namespace App\Http\Middleware;

use App\Http\ApiError;
use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

class EnsureIdempotency
{
    use DetectsConcurrencyErrors;

    public const HEADER = 'Idempotency-Key';

    public const REPLAYED_HEADER = 'Idempotent-Replayed';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header(self::HEADER);

        if ($key === null || $key === '') {
            return ApiError::response(400, 'Send an Idempotency-Key header (a new UUID for each booking attempt).');
        }

        // Validate the key format
        if (preg_match('/^[\x21-\x7E]{1,255}$/', $key) !== 1) {
            return ApiError::response(400, 'Idempotency-Key must be 1 to 255 visible ASCII characters, e.g. a UUID.');
        }

        // get the user id
        $userId = $request->user()->id;

        // calculate request fingerprint then hash it
        $requestHash = $this->fingerprint($request);

        $claim = $this->claim($userId, $key, $requestHash);

        if ($claim instanceof Response) {
            return $claim;
        }

        return $this->runAndRemember($claim, $request, $next);
    }

    // We need to guarantee that only one request gets permission to execute the booking.
    // claim() method tries to achieve this by creating a database record.

    private function claim(int $userId, string $key, string $requestHash): IdempotencyKey|Response
    {
        // try success return and stop if try failed catch run and rest code also run one by one
        try {
            return IdempotencyKey::create([
                'user_id' => $userId,
                'key' => $key,
                'request_hash' => $requestHash,
                // This request has claimed the idempotency key and is currently processing the operation.
                'status' => IdempotencyKey::PROCESSING,
                'expires_at' => now()->addHours(config('tatkal.idempotency_key_ttl_hours')),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another request already holds this key: decide below.
        }

        // Assume the request has already failed to insert a new record because the same (user_id, key) combination exists.
        // if catch found duplicate entry then we retrive the respective users details and its key
        $existing = IdempotencyKey::where('user_id', $userId)->where('key', $key)->first();

        // if the request failed inside booking controller then db roll back delete the idempotency db row with its key so it show null
        if ($existing === null) {
            return $this->inProgress();
        }

        // Past its time to live but not pruned yet: the key is free again.
        if ($existing->expires_at->isPast()) {
            return $this->takeOver($existing, $requestHash) ?? $this->inProgress();
        }

        // if the user and key is same but fingerprint (body) is different
        if (! hash_equals($existing->request_hash, $requestHash)) {
            return ApiError::response(
                422,
                'This Idempotency-Key was already used with a different request body. Use a new key for a new booking.',
                code: 'idempotency_key_reused',
            );
        }

        // Same key, same body, status is COMPLETED
        if ($existing->status === IdempotencyKey::COMPLETED) {
            return $this->replay($existing);
        }

        // Same key, same body, but status is PROCESSING
        // This means if a request remains in PROCESSING for more than 60 seconds without updating its updated_at, another request may take over.
        $staleBefore = now()->subSeconds(config('tatkal.idempotency_stale_after_seconds'));

        if ($existing->updated_at->lt($staleBefore)) {
            $claim = $this->takeOver($existing, $requestHash);

            if ($claim !== null) {
                return $claim;
            }
        }

        return $this->inProgress();
    }

    // saying client for a retry
    private function inProgress(): JsonResponse
    {
        return ApiError::response(
            409,
            'A request with this Idempotency-Key is already in progress. Retry in a moment with the same key.',
            code: 'idempotency_key_in_progress',
        );
    }

    // The old idempotency key is expired, so middleware allows a new request to take ownership of it.
    private function takeOver(IdempotencyKey $existing, string $requestHash): ?IdempotencyKey
    {
        $taken = IdempotencyKey::whereKey($existing->id)
            ->where('updated_at', $existing->updated_at)
            ->update([
                'request_hash' => $requestHash,
                'status' => IdempotencyKey::PROCESSING,
                'response_code' => null,
                'response_body' => null,
                'expires_at' => now()->addHours(config('tatkal.idempotency_key_ttl_hours')),
            ]);

        return $taken === 1 ? $existing->fresh() : null;
    }

    /**
     * Run the booking and "remember the answer" step in one transaction,
     * so there is never a booking without a saved key, or a saved key without a booking.
     *
     * @param  Closure(Request): (Response)  $next
     */
    private function runAndRemember(IdempotencyKey $claim, Request $request, Closure $next): Response
    {
        $attempts = max(1, (int) config('tatkal.deadlock_attempts'));

        for ($attempt = 1; ; $attempt++) {
            DB::beginTransaction();

            try {
                // Exceptions inside the controller are already turned into error responses here.
                $response = $next($request);
            } catch (Throwable $exception) {
                DB::rollBack();
                $claim->delete();

                throw $exception;
            }

            if (! $this->lostADeadlock($response) && ! $this->berthsAreBusy($response)) {
                break;
            }

            // Undo everything (after a deadlock MySQL already has) and release our locks, so running the booking again is safe.
            DB::rollBack();

            if ($attempt >= $attempts) {
                $claim->delete();

                return ApiError::response(
                    503,
                    'Too many people are booking these berths at once. Retry in a moment with the same Idempotency-Key.',
                    headers: ['Retry-After' => '1'],
                    code: 'busy_try_again',
                );
            }

            // Wait a short, random time, so a rival can finish and the two do not collide again straight away.
            usleep(random_int(10_000, 50_000) * $attempt);
        }

        // after try successfully return from booking controller with its response and store as $respose
        if ($this->shouldRemember($response)) {
            $claim->update([
                'status' => IdempotencyKey::COMPLETED,
                'response_code' => $response->getStatusCode(),
                'response_body' => $response->getContent(),
            ]);
            DB::commit();

            return $response;
        }

        // 422, 5xx...: undo any half-done work and free the key for a corrected retry.
        DB::rollBack();
        $claim->delete();

        return $response;
    }

    /**
     * Was the booking rolled back as a deadlock victim (MySQL error 1213)?
     * Laravel has already turned the exception into a 500 response; the exception stays on it.
     * Each deadlock is still reported to the log, so you can see how often they happen.
     */
    private function lostADeadlock(Response $response): bool
    {
        $exception = $response->exception ?? null;

        return $exception instanceof Throwable && $this->causedByConcurrencyError($exception);
    }

    /**
     * Too few free berths, but only because other bookings have them locked (see BookingController@store).
     */
    private function berthsAreBusy(Response $response): bool
    {
        return ($response->exception ?? null) instanceof ServiceUnavailableHttpException;
    }

    private function shouldRemember(Response $response): bool
    {
        return $response->isSuccessful() || $response->getStatusCode() === Response::HTTP_CONFLICT;
    }

    // It creates a response using the previously saved response body and status code.
    private function replay(IdempotencyKey $existing): Response
    {
        return new Response($existing->response_body, $existing->response_code, [
            'Content-Type' => 'application/json',
            self::REPLAYED_HEADER => 'true',
        ]);
    }

    // not only checking the idempotency key , also checking whether the client is sending the same request body with that key.
    // so we create a unique hash calculated from the request details.

    private function fingerprint(Request $request): string
    {
        return hash('sha256', $request->method().' '.$request->path().' '.json_encode($this->sortKeys($request->all())));
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */

    // although the request body of two identical request is same but there JSON objects can have different key orders. so they can generate different hast
    // so before hashing we have to give them a proper order .
    private function sortKeys(array $data): array
    {
        foreach ($data as $field => $value) {
            if (is_array($value)) {
                $data[$field] = $this->sortKeys($value);
            }
        }

        if (! array_is_list($data)) {
            // ksort sort the array keys albhabatically
            ksort($data);
        }

        return $data;
    }
}
