<?php

declare(strict_types=1);

namespace Compressor\Exception;

/**
 * HTTP 409: for example, a request with the same idempotency key is still running.
 */
class ConflictException extends ApiException
{
}
