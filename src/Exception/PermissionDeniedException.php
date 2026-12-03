<?php

declare(strict_types=1);

namespace Compressor\Exception;

/**
 * HTTP 403: the plan does not include API access.
 */
class PermissionDeniedException extends ApiException
{
}
