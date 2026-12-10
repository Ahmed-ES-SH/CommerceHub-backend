<?php

namespace App\Support;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Builds the unified API error body `{code, message, errors, details?}` (contracts/README.md
 * §Error shape) and maps framework exceptions onto it.
 */
final class ApiErrorResponse
{
    /**
     * @param  array<string, list<string>>|null  $errors  field => messages, only for VALIDATION_FAILED
     * @param  array<string, mixed>|null  $details
     * @param  array<string, string>  $headers
     */
    public static function make(
        ErrorCode $code,
        string $message,
        ?array $errors = null,
        ?array $details = null,
        array $headers = [],
    ): JsonResponse {
        $body = ['code' => $code->value, 'message' => $message, 'errors' => $errors];

        if ($details !== null) {
            $body['details'] = $details;
        }

        return new JsonResponse($body, $code->httpStatus(), $headers);
    }

    /**
     * Maps an exception that Laravel has already prepared (models and policies turned into HTTP
     * exceptions) to an error response, or returns null to leave it to the default renderer.
     */
    public static function fromThrowable(Throwable $exception): ?JsonResponse
    {
        if ($exception instanceof ValidationException) {
            return self::make(ErrorCode::ValidationFailed, $exception->getMessage(), errors: $exception->errors());
        }

        if ($exception instanceof AuthenticationException) {
            return self::make(ErrorCode::Unauthenticated, 'Unauthenticated.');
        }

        if (! $exception instanceof HttpExceptionInterface) {
            return null;
        }

        $code = match ($exception->getStatusCode()) {
            403 => ErrorCode::Forbidden,
            404 => ErrorCode::NotFound,
            429 => ErrorCode::TooManyRequests,
            default => null,
        };

        return $code === null ? null : self::make($code, self::messageFor($code, $exception), headers: $exception->getHeaders());
    }

    /**
     * Keeps a policy's own denial message, but never leaks framework internals such as the
     * "No query results for model [...]" text of a missing model.
     */
    private static function messageFor(ErrorCode $code, HttpExceptionInterface $exception): string
    {
        return match ($code) {
            ErrorCode::NotFound => 'Not found.',
            ErrorCode::TooManyRequests => 'Too many requests.',
            default => $exception->getMessage() !== '' ? $exception->getMessage() : 'This action is unauthorized.',
        };
    }
}
