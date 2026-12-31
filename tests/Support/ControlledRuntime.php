<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Tests\Support;

use Componenta\Queue\Console\ProcessRuntimeInterface;

final class ControlledRuntime implements ProcessRuntimeInterface
{
    // This clock advances only during sleep or explicit test actions. Fail a busy loop deterministically.
    private int $remainingReadings = 1_000;
    public int $now = 0;
    public int $memory = 100;
    public array $sleeps = [];
    public ?\Closure $afterSleep = null;

    public function nanoseconds(): int
    {
        if (--$this->remainingReadings < 0) {
            throw new \LogicException('Worker did not stop within the simulated clock budget.');
        }
        return $this->now;
    }
    public function memoryBytes(): int
    {
        return $this->memory;
    }
    public function sleep(int $microseconds): void
    {
        $this->sleeps[] = $microseconds;
        $this->now += $microseconds * 1_000;
        if ($this->afterSleep !== null) {
            ($this->afterSleep)();
        }
    }
}
