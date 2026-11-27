<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Tests\Support;

use Componenta\Queue\Console\ProcessRuntimeInterface;

final class ControlledRuntime implements ProcessRuntimeInterface
{
    public int $now = 0;
    public int $memory = 100;
    public array $sleeps = [];
    public ?\Closure $afterSleep = null;

    public function nanoseconds(): int
    {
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
