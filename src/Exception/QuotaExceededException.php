<?php

declare(strict_types=1);

namespace Compressor\Exception;

/**
 * HTTP 402: the monthly quota is used up.
 */
class QuotaExceededException extends ApiException
{
}
