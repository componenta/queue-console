<?php

declare(strict_types=1);

namespace Componenta\Queue\Console;

final readonly class RunReport
{
    public function __construct(public int $processed, public StopReason $reason, public int $elapsedMilliseconds)
    {
        if ($processed < 0 || $elapsedMilliseconds < 0) {
            throw new \InvalidArgumentException('Run counters must be non-negative.');
        }
    }
}
