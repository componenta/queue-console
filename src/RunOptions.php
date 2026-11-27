<?php

declare(strict_types=1);

namespace Componenta\Queue\Console;

final readonly class RunOptions
{
    public const int MAX_MILLISECONDS = 9_223_372_036_854;

    public function __construct(
        public ?int $maxMessages = null,
        public ?int $maxRuntimeMilliseconds = null,
        public ?int $maxMemoryBytes = null,
        public int $idleWaitMilliseconds = 1_000,
        public bool $stopWhenEmpty = false,
    ) {
        foreach ([$maxMessages, $maxRuntimeMilliseconds, $maxMemoryBytes] as $limit) {
            if ($limit !== null && $limit < 0) {
                throw new \InvalidArgumentException('Run limits must be non-negative, or null to disable them.');
            }
        }
        if ($maxRuntimeMilliseconds !== null && $maxRuntimeMilliseconds > self::MAX_MILLISECONDS) {
            throw new \InvalidArgumentException('Runtime milliseconds exceed the monotonic integer range.');
        }
        if ($idleWaitMilliseconds < 1 || $idleWaitMilliseconds > self::MAX_MILLISECONDS) {
            throw new \InvalidArgumentException('Idle wait must be positive and within the monotonic integer range.');
        }
    }
}
