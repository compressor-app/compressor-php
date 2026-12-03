<?php

declare(strict_types=1);

namespace Compressor\Exception;

/**
 * The API could not be reached: DNS, connection or TLS failure, or a dropped connection.
 */
class ConnectionException extends CompressorException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
