<?php

declare(strict_types=1);

namespace Compressor\Exception;

use Compressor\Job;

/**
 * The job ended with the status `failed`.
 */
class JobFailedException extends CompressorException
{
    /** The error code of the job, such as `processing_failed`. */
    public readonly string $errorCode;

    public function __construct(public readonly Job $job)
    {
        $this->errorCode = $job->error['code'] ?? 'processing_failed';

        parent::__construct($job->error['message'] ?? sprintf('Job %s failed.', $job->id));
    }
}
