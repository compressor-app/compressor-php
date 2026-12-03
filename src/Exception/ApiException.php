<?php

declare(strict_types=1);

namespace Compressor\Exception;

/**
 * The API answered with an error status.
 *
 * `getMessage()` is the human-readable message of the API and may change over
 * time. Branch on `$errorCode`, which is stable.
 */
class ApiException extends CompressorException
{
    /**
     * @param int         $status    The HTTP status code. Also returned by `getCode()`.
     * @param string|null $errorCode The `code` of the API error, such as `validation_failed`.
     * @param string|null $requestId The request ID (`id` in the error body, or the `X-Request-Id` header).
     * @param mixed       $body      The decoded response body, or the raw string when it is not JSON.
     */
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly ?string $errorCode = null,
        public readonly ?string $requestId = null,
        public readonly mixed $body = null,
    ) {
        parent::__construct($message, $status);
    }

    /**
     * Builds the exception class that matches an HTTP error response.
     *
     * @internal
     */
    public static function fromResponse(
        int $status,
        string $rawBody,
        ?string $requestIdHeader = null,
        ?string $retryAfterHeader = null,
    ): self {
        $body = json_decode($rawBody, true);
        if (!is_array($body)) {
            $body = $rawBody;
        }

        $message = null;
        $code = null;
        $requestId = null;
        if (is_array($body)) {
            $message = is_string($body['message'] ?? null) ? $body['message'] : null;
            $code = is_string($body['code'] ?? null) ? $body['code'] : null;
            $requestId = is_string($body['id'] ?? null) ? $body['id'] : null;
        }
        $message ??= sprintf('The Compressor API answered with HTTP %d.', $status);
        $requestId ??= $requestIdHeader;

        if ($status === 429) {
            $retryAfter = $retryAfterHeader !== null && ctype_digit(trim($retryAfterHeader))
                ? (int) trim($retryAfterHeader)
                : null;

            return new RateLimitException($message, $status, $code, $requestId, $body, $retryAfter);
        }

        if ($status === 422 && $code === 'validation_failed') {
            return new ValidationException($message, $status, $code, $requestId, $body);
        }

        $class = match (true) {
            $status === 400 => BadRequestException::class,
            $status === 401 => AuthenticationException::class,
            $status === 402 => QuotaExceededException::class,
            $status === 403 => PermissionDeniedException::class,
            $status === 404 => NotFoundException::class,
            $status === 409 => ConflictException::class,
            $status === 413 => FileTooLargeException::class,
            $status === 415 => UnsupportedMediaException::class,
            $status === 422 => UnprocessableEntityException::class,
            $status >= 500 => InternalServerException::class,
            default => self::class,
        };

        return new $class($message, $status, $code, $requestId, $body);
    }
}
