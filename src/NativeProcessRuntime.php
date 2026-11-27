<?php

declare(strict_types=1);

namespace Componenta\Queue\Console;

final class NativeProcessRuntime implements ProcessRuntimeInterface
{
    public function nanoseconds(): int
    {
        $value = hrtime(true);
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
        usleep($microseconds);
    }
}
