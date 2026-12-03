<?php

declare(strict_types=1);

namespace Compressor\Exception;

/**
 * HTTP 429: too many requests in the current window.
 */
class RateLimitException extends ApiException
{
    /**
     * @param int|null $retryAfter Seconds to wait, from the `Retry-After` response header.
     */
    public function __construct(
        string $message,
        int $status,
        ?string $errorCode = null,
        ?string $requestId = null,
        mixed $body = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $status, $errorCode, $requestId, $body);
    }
}
