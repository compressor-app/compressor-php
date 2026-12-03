<?php

declare(strict_types=1);

namespace Compressor\Exception;

/**
 * HTTP 500 and above: something went wrong on the server.
 */
class InternalServerException extends ApiException
{
}
