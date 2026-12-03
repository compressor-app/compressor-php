<?php

declare(strict_types=1);

namespace Compressor;

/**
 * Time source used for retry delays and for polling in `jobs->wait()`.
 *
 * The default implementation uses the system clock. Pass your own to
 * `new Client(clock: ...)` to control sleeping, for example in tests.
 */
interface Clock
{
    /**
     * The current time in seconds. Only differences between two calls are used.
     */
    public function now(): float;

    /**
     * Pauses for the given number of seconds.
     */
    public function sleep(float $seconds): void;
}
