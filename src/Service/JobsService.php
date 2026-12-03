<?php

declare(strict_types=1);

namespace Compressor\Service;

use Compressor\Exception\CompressorException;
use Compressor\Exception\JobFailedException;
use Compressor\Exception\WaitTimeoutException;
use Compressor\Internal\Json;
use Compressor\Internal\Transport;
use Compressor\Job;
use Compressor\Options;

/**
 * `$client->jobs`
 *
 * @phpstan-import-type RequestOptions from Options
 */
final class JobsService
{
    /** Default overall timeout of `wait()`, in seconds. */
    public const DEFAULT_WAIT_TIMEOUT = 900.0;

    private const FIRST_INTERVAL = 1.0;
    private const MAX_INTERVAL = 5.0;
    private const INTERVAL_GROWTH = 1.5;

    /**
     * @internal
     */
    public function __construct(private readonly Transport $transport)
    {
    }

    /**
     * Returns the job in its current state.
     *
     * A failed job is returned like any other, with the status `failed` and
     * the reason in `$job->error`; this method does not throw for it.
     *
     * @param RequestOptions $requestOptions
     *
     * @throws CompressorException
     */
    public function get(string $id, array $requestOptions = []): Job
    {
        if ($id === '') {
            throw new \InvalidArgumentException('The job ID is empty.');
        }

        $response = $this->transport->api('GET', '/v1/jobs/' . rawurlencode($id), null, $requestOptions);

        return Job::fromArray(Json::decodeResponse($response), $this->transport);
    }

    /**
     * Polls the job until it has finished and returns the completed job.
     *
     * @param int|float|null $interval Seconds between polls. By default the first poll comes
     *                                 after 1 second and the interval grows to 5 seconds.
     * @param int|float|null $timeout  Seconds to wait overall. 15 minutes by default.
     *
     * @throws JobFailedException   When the job ends with the status `failed`.
     * @throws WaitTimeoutException When the job has not finished within the timeout.
     * @throws CompressorException
     */
    public function wait(string $id, int|float|null $interval = null, int|float|null $timeout = null): Job
    {
        if ($id === '') {
            throw new \InvalidArgumentException('The job ID is empty.');
        }
        if ($interval !== null && $interval <= 0) {
            throw new \InvalidArgumentException('The interval must be a positive number of seconds.');
        }
        if ($timeout !== null && $timeout <= 0) {
            throw new \InvalidArgumentException('The timeout must be a positive number of seconds.');
        }

        $timeout = (float) ($timeout ?? self::DEFAULT_WAIT_TIMEOUT);
        $delay = (float) ($interval ?? self::FIRST_INTERVAL);
        $clock = $this->transport->clock();
        $deadline = $clock->now() + $timeout;

        while (true) {
            $remaining = $deadline - $clock->now();
            if ($remaining <= 0) {
                throw new WaitTimeoutException($id, $timeout);
            }

            $clock->sleep(min($delay, $remaining));
            $job = $this->get($id);

            if ($job->status === Job::STATUS_COMPLETED) {
                return $job;
            }
            if ($job->status === Job::STATUS_FAILED) {
                throw new JobFailedException($job);
            }

            if ($interval === null) {
                $delay = min(self::MAX_INTERVAL, $delay * self::INTERVAL_GROWTH);
            }
        }
    }
}
