<?php

declare(strict_types=1);

namespace Componenta\Queue\Console;

use Componenta\Queue\Console\Exception\WorkerRunException;
use Componenta\Queue\ProcessingResult;

use function min;

/** Runs complete core steps and owns lazy session creation and final cleanup. */
final readonly class WorkerLoop
{
    public function __construct(private ProcessRuntimeInterface $runtime = new NativeProcessRuntime())
    {
    }

    /** @param callable():WorkerSession $open */
    public function run(callable $open, RunOptions $options, StopRequest $stop): RunReport
    {
        $start = $this->runtime->nanoseconds();
        $session = null;
        $runError = null;
        $processed = 0;
        try {
            while (true) {
                if (($reason = $this->stopReason($options, $stop, $processed, $start)) !== null) {
                    return new RunReport($processed, $reason, $this->elapsed($start));
                }
                if ($session === null) {
                    $session = $open();
                    // Factory work can consume the runtime budget or receive a stop signal.
                    continue;
                }
                $result = $session->processOne();
                if ($result !== ProcessingResult::Idle) {
                    if ($processed === PHP_INT_MAX) {
                        throw new \OverflowException('The processed-delivery counter is exhausted.');
                    }
                    ++$processed;
                    continue;
                }
                if ($options->stopWhenEmpty) {
                    return new RunReport($processed, StopReason::EmptyPoll, $this->elapsed($start));
                }
                $idleStart = $this->runtime->nanoseconds();
                while ($this->elapsed($idleStart) < $options->idleWaitMilliseconds
                    && $this->stopReason($options, $stop, $processed, $start) === null) {
                    $remaining = $options->idleWaitMilliseconds - $this->elapsed($idleStart);
                    if ($options->maxRuntimeMilliseconds !== null) {
                        $remaining = min($remaining, $options->maxRuntimeMilliseconds - $this->elapsed($start));
                    }
                    if ($remaining > 0) {
                        $this->runtime->sleep(min(50, $remaining) * 1_000);
                    }
                }
            }
        } catch (\Throwable $error) {
            $runError = $error;
            throw $error;
        } finally {
            if ($session !== null) {
                try {
                    $session->close();
                } catch (\Throwable $closeError) {
                    if ($runError !== null) {
                        throw new WorkerRunException($runError, $closeError);
                    }
                    throw $closeError;
                }
            }
        }
    }

    /** @phpstan-impure Reads changing process time, memory and asynchronous stop state. */
    private function stopReason(RunOptions $options, StopRequest $stop, int $processed, int $start): ?StopReason
    {
        if ($stop->isRequested()) {
            return StopReason::Requested;
        }
        if ($options->maxMessages !== null && $processed >= $options->maxMessages) {
            return StopReason::MessageLimit;
        }
        if ($options->maxRuntimeMilliseconds !== null && $this->elapsed($start) >= $options->maxRuntimeMilliseconds) {
            return StopReason::RuntimeLimit;
        }
        if ($options->maxMemoryBytes !== null && $this->runtime->memoryBytes() >= $options->maxMemoryBytes) {
            return StopReason::MemoryLimit;
        }
        return null;
    }

    private function elapsed(int $start): int
    {
        $now = $this->runtime->nanoseconds();
        if ($start < 0 || $now < $start) {
            throw new \RuntimeException('The process runtime violated its monotonic clock contract.');
        }
        return intdiv($now - $start, 1_000_000);
    }
}
