<?php

namespace App\Http;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ApiError
{
    /**
     * Short machine-readable names, so a client can branch on "code" instead of the text.
     *
     * @var array<int, string>
     */
    private const CODES = [
        400 => 'bad_request',
        401 => 'unauthenticated',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        409 => 'conflict',
        422 => 'validation_failed',
        429 => 'too_many_requests',
    ];

    /**
     * Turn any exception into the standard error response.
     */
    public static function fromException(Throwable $exception): ?JsonResponse
    {
        // Already a finished response (rare): let Laravel send it as it is.
        if ($exception instanceof HttpResponseException) {
            return null;
        }

        if ($exception instanceof ValidationException) {
            return self::response($exception->status, $exception->getMessage(), $exception->errors());
        }

        if ($exception instanceof AuthenticationException) {
            return self::response(401, 'Log in first: send "Authorization: Bearer <token>".');
        }

        if ($exception instanceof HttpExceptionInterface) {
            return self::response(
                $exception->getStatusCode(),
                self::httpMessage($exception),
                headers: $exception->getHeaders(),
            );
        }

        // A bug. Never show the real message to clients outside local debugging.
        $message = config('app.debug')
            ? class_basename($exception).': '.$exception->getMessage()
            : 'Something went wrong on our side.';

        return self::response(500, $message);
    }

    /**
     * @param  array<string, array<int, string>>|null  $fields  validation messages per field (422 only)
     * @param  array<string, string>  $headers
     * @param  string|null  $code  a more specific code than the status gives, e.g. "idempotency_key_in_progress"
     */
    public static function response(int $status, string $message, ?array $fields = null, array $headers = [], ?string $code = null): JsonResponse
    {
        $error = [
            'status' => $status,
            'code' => $code ?? self::CODES[$status] ?? ($status >= 500 ? 'server_error' : 'error'),
            'message' => $message,
        ];

        if ($fields !== null) {
            $error['fields'] = $fields;
        }

        return new JsonResponse(['error' => $error], $status, $headers);
    }

    /**
     * firstOrFail() gives "No query results for model [App\Models\Booking] 123";
     * clients get "Booking not found." instead. Empty messages get the HTTP status text.
     */
    private static function httpMessage(HttpExceptionInterface&Throwable $exception): string
    {
        $previous = $exception->getPrevious();

        if ($previous instanceof ModelNotFoundException) {
            return class_basename($previous->getModel()).' not found.';
        }

        return $exception->getMessage() !== ''
            ? $exception->getMessage()
            : (Response::$statusTexts[$exception->getStatusCode()] ?? 'Error').'.';
    }
}
