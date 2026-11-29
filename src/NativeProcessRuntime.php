<?php

declare(strict_types=1);

namespace Componenta\Queue\Console;

use Componenta\Clock\MonotonicClock;
use Componenta\Clock\MonotonicClockInterface;
use Componenta\Clock\NativeSleeper;
use Componenta\Clock\SleeperInterface;

final class NativeProcessRuntime implements ProcessRuntimeInterface
{
    public function __construct(
        private readonly MonotonicClockInterface $clock = new MonotonicClock(),
        private readonly SleeperInterface $sleeper = new NativeSleeper(),
    ) {
    }

    public function nanoseconds(): int
    {
        $value = $this->clock->nowNanoseconds();
        if (!is_int($value)) {
            throw new \RuntimeException('A 64-bit monotonic process clock is required.');
        }
        return $value;
    }

    public function memoryBytes(): int
    {
        return memory_get_usage(true);
    }

    public function sleep(int $microseconds): void
    {
        if ($microseconds < 1) {
            throw new \InvalidArgumentException('Sleep duration must be positive.');
        }
        $this->sleeper->sleepMicroseconds($microseconds);
    }
}
