<?php

declare(strict_types=1);

namespace Compressor\Exception;

/**
 * The request did not finish within the timeout.
 */
class TimeoutException extends ConnectionException
{
}
