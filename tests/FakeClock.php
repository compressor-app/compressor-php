<?php

declare(strict_types=1);

namespace Compressor\Tests;

use Compressor\Clock;

/**
 * A clock that never really sleeps: sleeping only moves its time forward.
 */
final class FakeClock implements Clock
{
    /** @var list<float> */
    public array $sleeps = [];

    private float $time = 1000.0;

    public function now(): float
    {
        return $this->time;
    }

    public function sleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
        $this->time += $seconds;
    }
}
