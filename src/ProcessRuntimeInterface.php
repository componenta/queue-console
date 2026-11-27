<?php

declare(strict_types=1);

namespace Componenta\Queue\Console;

/** Process measurements and interruptible waits used by the loop, independent of wall-clock time. */
interface ProcessRuntimeInterface
{
    /** Returns non-negative monotonic nanoseconds on the required 64-bit runtime. */
    public function nanoseconds(): int;
    public function memoryBytes(): int;
    /** May return early when interrupted; callers remeasure elapsed time. */
    public function sleep(int $microseconds): void;
}
