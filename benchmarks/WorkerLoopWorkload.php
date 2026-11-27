<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Benchmarks;

use Componenta\Queue\Codec\JsonMessageCodec;
use Componenta\Queue\Console\RunOptions;
use Componenta\Queue\Console\StopReason;
use Componenta\Queue\Console\StopRequest;
use Componenta\Queue\Console\WorkerLoop;
use Componenta\Queue\Console\WorkerSession;
use Componenta\Queue\FailureQuery;
use Componenta\Queue\Handler\CallbackHandler;
use Componenta\Queue\InMemory\InMemoryQueue;
use Componenta\Queue\Message;
use Componenta\Queue\MessageLimits;
use Componenta\Queue\MessageType;
use Componenta\Queue\Retry\NoRetryPolicy;
use Componenta\Queue\Worker;
use Psr\Clock\ClockInterface;

/** Measures consumption and session close; publication and assertions are untimed. */
function consume(string $subject, int $count): float
{
    $codec = new JsonMessageCodec(new MessageLimits(4_096, 16_384, 4_096, 8));
    $clock = new readonly class () implements ClockInterface {
        private \DateTimeImmutable $instant;
        public function __construct()
        {
            $this->instant = new \DateTimeImmutable('2026-11-27T12:00:00Z');
        }
        public function now(): \DateTimeImmutable
        {
            return $this->instant;
        }
    };
    $queue = new InMemoryQueue('benchmark', $codec, $clock, 30_000, 3);
    $publisher = $queue->publisher();
    $type = new MessageType('benchmark.work', 1);
    $body = str_repeat('x', 256);
    for ($index = 0; $index < $count; ++$index) {
        $publisher->publish(new Message('message-' . $index, $type, $body));
    }
    $handled = 0;
    $handler = new CallbackHandler(static function () use (&$handled): void {
        ++$handled;
    });
    $receiver = $queue->receiver();
    if ($subject === 'core-worker') {
        $worker = new Worker($receiver, $codec, $handler, new NoRetryPolicy());
        $started = hrtime(true);
        try {
            for ($index = 0; $index < $count; ++$index) {
                $worker->processOne();
            }
        } finally {
            $receiver->close();
        }
        $elapsed = hrtime(true) - $started;
    } else {
        $session = new WorkerSession($receiver, $codec, $handler, new NoRetryPolicy());
        $options = match ($subject) {
            'loop-message-limit' => new RunOptions(maxMessages: $count),
            'loop-all-limits' => new RunOptions(maxMessages: $count, maxRuntimeMilliseconds: 60_000, maxMemoryBytes: PHP_INT_MAX),
            default => throw new \InvalidArgumentException('Unknown benchmark subject.'),
        };
        $loop = new WorkerLoop();
        $stop = new StopRequest();
        $started = hrtime(true);
        $report = $loop->run(static fn (): WorkerSession => $session, $options, $stop);
        $elapsed = hrtime(true) - $started;
        if ($report->processed !== $count || $report->reason !== StopReason::MessageLimit) {
            throw new \RuntimeException('The worker loop did not reach its exact message limit.');
        }
    }
    $probe = $queue->receiver();
    try {
        if ($handled !== $count || $probe->receive() !== null || $queue->failures()->page(new FailureQuery(1))->items !== []) {
            throw new \RuntimeException('Every benchmark message must be handled and acknowledged exactly once.');
        }
    } finally {
        $probe->close();
    }
    return $elapsed / $count / 1_000;
}

function main(): void
{
    $subjects = ['core-worker', 'loop-message-limit', 'loop-all-limits'];
    $count = 2_000;
    $iterations = 7;
    $samples = array_fill_keys($subjects, []);
    foreach ($subjects as $subject) {
        consume($subject, 100);
    }
    for ($iteration = 0; $iteration < $iterations; ++$iteration) {
        // Rotate execution order to avoid always placing one subject first.
        for ($offset = 0; $offset < count($subjects); ++$offset) {
            $subject = $subjects[($iteration + $offset) % count($subjects)];
            gc_collect_cycles();
            $samples[$subject][] = consume($subject, $count);
        }
    }
    $results = [];
    foreach ($samples as $subject => $values) {
        $sorted = $values;
        sort($sorted, SORT_NUMERIC);
        $results[$subject] = [
            'medianMicroseconds' => $sorted[intdiv(count($sorted), 2)],
            'minimumMicroseconds' => $sorted[0],
            'maximumMicroseconds' => $sorted[array_key_last($sorted)],
            'samplesMicroseconds' => $values,
        ];
    }
    echo json_encode([
        'php' => PHP_VERSION,
        'opcacheCli' => ini_get('opcache.enable_cli'),
        'jit' => ini_get('opcache.jit'),
        'bodyBytes' => 256,
        'messagesPerIteration' => $count,
        'iterations' => $iterations,
        'unit' => 'microseconds per consumed message',
        'scope' => 'Local CPU consumption; no database, network or business handler work.',
        'results' => $results,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__) . '/vendor/autoload.php';
    main();
}
