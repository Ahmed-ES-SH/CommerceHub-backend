<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

/**
 * A domain error rendered in the unified API error format with a stable code (research R13).
 * Domain exceptions such as InsufficientStock extend it.
 */
class ApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $details  machine-readable extras, e.g. ['variant_ids' => [3, 7]]
     */
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message,
        public readonly ?array $details = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function render(): JsonResponse
    {
        return ApiErrorResponse::make($this->errorCode, $this->getMessage(), details: $this->details);
    }
}
