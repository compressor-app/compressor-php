<?php

declare(strict_types=1);

namespace Compressor\Exception;

/**
 * `jobs->wait()` gave up before the job finished. The job itself keeps running.
 */
class WaitTimeoutException extends CompressorException
{
    public function __construct(public readonly string $jobId, float $timeout)
    {
        parent::__construct(sprintf(
            'Job %s did not finish within %s seconds. It is still running; call jobs->wait() or jobs->get() again.',
            $jobId,
            rtrim(rtrim(number_format($timeout, 3, '.', ''), '0'), '.'),
        ));
    }
}
