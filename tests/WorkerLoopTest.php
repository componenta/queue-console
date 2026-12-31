<?php

declare(strict_types=1);

use Componenta\Queue\Console\RunOptions;
use Componenta\Queue\Console\RunReport;
use Componenta\Queue\Console\StopReason;
use Componenta\Queue\Console\StopRequest;
use Componenta\Queue\Console\Tests\Support\QueueFixture;
use Componenta\Queue\Console\WorkerLoop;
use Componenta\Queue\Console\WorkerSession;
use Componenta\Queue\Console\Exception\WorkerRunException;
use Componenta\Queue\Console\Tests\Support\ControlledRuntime;
use Componenta\Queue\Console\Tests\Support\ObservedReceiver;
use Componenta\Queue\Exception\ProcessingException;
use Componenta\Queue\Handler\CallbackHandler;
use Componenta\Queue\Retry\NoRetryPolicy;

it('processes exactly the configured number of deliveries and closes its session', function (): void {
    $fixture = new QueueFixture();
    $fixture->publish('first');
    $fixture->publish('second');
    $calls = [];
    $session = $fixture->session(function ($message) use (&$calls): void {
        $calls[] = $message->id;
    });

    $report = (new WorkerLoop())->run(fn () => $session, new RunOptions(maxMessages: 1), new StopRequest());

    expect($calls)->toBe(['first'])->and($report->processed)->toBe(1)->and($report->reason)->toBe(StopReason::MessageLimit);
    expect(fn () => $session->processOne())->toThrow(\Componenta\Queue\Exception\ReceiverClosedException::class);
    $delivery = $fixture->queue->receiver()->receive();
    expect($fixture->codec->decode($delivery->raw())->id)->toBe('second');
});

it('treats a zero limit as stop before resolving a worker factory', function (): void {
    $calls = 0;
    $open = function () use (&$calls): never {
        ++$calls;
        throw new RuntimeException('Must remain lazy.');
    };
    $report = (new WorkerLoop())->run($open, new RunOptions(maxMessages: 0), new StopRequest());
    expect($calls)->toBe(0)->and($report->processed)->toBe(0)->and($report->reason)->toBe(StopReason::MessageLimit);
});

it('drains a handler that requests stop and never starts the next poll', function (): void {
    $fixture = new QueueFixture();
    $fixture->publish('first');
    $fixture->publish('second');
    $stop = new StopRequest();
    $calls = [];
    $handler = function ($message) use ($stop, &$calls): void {
        $calls[] = $message->id;
        $stop->request();
    };
    $open = fn () => $fixture->session($handler);
    $report = (new WorkerLoop())->run($open, new RunOptions(), $stop);
    expect($report->reason)->toBe(StopReason::Requested)->and($calls)->toBe(['first']);
    $delivery = $fixture->queue->receiver()->receive();
    expect($fixture->codec->decode($delivery->raw())->id)->toBe('second');
});

it('honors a runtime deadline while idle without spinning or adding another poll', function (): void {
    $runtime = new ControlledRuntime();
    $receiver = new ObservedReceiver();
    $fixture = new QueueFixture();
    $session = new WorkerSession($receiver, $fixture->codec, new CallbackHandler(static function (): void {
    }), new NoRetryPolicy());
    $runtime->afterSleep = static function () use ($runtime): void {
        if ($runtime->now > 101_000_000) {
            throw new LogicException('Idle sleep exceeded the runtime deadline.');
        }
    };
    $report = (new WorkerLoop($runtime))->run(fn () => $session, new RunOptions(maxRuntimeMilliseconds: 101, idleWaitMilliseconds: 5_000), new StopRequest());
    expect($report->reason)->toBe(StopReason::RuntimeLimit)->and($report->elapsedMilliseconds)->toBe(101)
        ->and($runtime->sleeps)->toBe([50_000, 50_000, 1_000])->and($receiver->polls)->toBe(1)->and($receiver->closed)->toBeTrue();
});

it('rechecks stop requests between bounded idle waits', function (): void {
    $runtime = new ControlledRuntime();
    $stop = new StopRequest();
    $runtime->afterSleep = $stop->request(...);
    $receiver = new ObservedReceiver();
    $fixture = new QueueFixture();
    $session = new WorkerSession($receiver, $fixture->codec, new CallbackHandler(static function (): void {
    }), new NoRetryPolicy());
    $report = (new WorkerLoop($runtime))->run(fn () => $session, new RunOptions(idleWaitMilliseconds: 5_000), $stop);
    expect($report->reason)->toBe(StopReason::Requested)->and($runtime->sleeps)->toBe([50_000])
        ->and($receiver->polls)->toBe(1)->and($receiver->closed)->toBeTrue();
});

it('drains work that crosses a soft runtime or memory limit', function (string $limit): void {
    $runtime = new ControlledRuntime();
    $fixture = new QueueFixture();
    $fixture->publish('first');
    $fixture->publish('second');
    $handler = static function () use ($runtime): void {
        $runtime->now = 200_000_000;
        $runtime->memory = 1_000;
    };
    $options = $limit === 'runtime' ? new RunOptions(maxRuntimeMilliseconds: 100) : new RunOptions(maxMemoryBytes: 500);
    $report = (new WorkerLoop($runtime))->run(fn () => $fixture->session($handler), $options, new StopRequest());
    expect($report->processed)->toBe(1)->and($report->reason)->toBe($limit === 'runtime' ? StopReason::RuntimeLimit : StopReason::MemoryLimit);
    $delivery = $fixture->queue->receiver()->receive();
    expect($fixture->codec->decode($delivery->raw())->id)->toBe('second');
})->with(['runtime', 'memory']);

it('does not resolve a session for zero runtime or memory limits', function (array $settings, StopReason $reason): void {
    $options = new RunOptions(...$settings);
    $calls = 0;
    $open = function () use (&$calls): never {
        ++$calls;
        throw new RuntimeException('Unexpected factory.');
    };
    $report = (new WorkerLoop(new ControlledRuntime()))->run($open, $options, new StopRequest());
    expect($report->reason)->toBe($reason)->and($calls)->toBe(0);
})->with([
    [['maxRuntimeMilliseconds' => 0], StopReason::RuntimeLimit],
    [['maxMemoryBytes' => 0], StopReason::MemoryLimit],
]);

it('stops after a failed delivery counts toward the message limit', function (): void {
    $fixture = new QueueFixture();
    $fixture->publish('first');
    $fixture->publish('second');
    $handler = static function (): never {
        throw new DomainException('application failure');
    };
    $report = (new WorkerLoop())->run(fn () => $fixture->session($handler), new RunOptions(maxMessages: 1), new StopRequest());
    expect($report->processed)->toBe(1)->and($report->reason)->toBe(StopReason::MessageLimit);
    expect($fixture->queue->failures()->page(new \Componenta\Queue\FailureQuery(10))->items)->toHaveCount(1);
    expect($fixture->codec->decode($fixture->queue->receiver()->receive()->raw())->id)->toBe('second');
});

it('propagates infrastructure failure and never retries the closed worker', function (): void {
    $failure = new RuntimeException('infrastructure');
    $receiver = new ObservedReceiver($failure);
    $fixture = new QueueFixture();
    $session = new WorkerSession($receiver, $fixture->codec, new CallbackHandler(static function (): void {
    }), new NoRetryPolicy());
    $caught = null;
    try {
        (new WorkerLoop())->run(fn () => $session, new RunOptions(), new StopRequest());
    } catch (Throwable $error) {
        $caught = $error;
    }
    expect($caught)->toBe($failure)->and($receiver->polls)->toBe(1)->and($receiver->closed)->toBeTrue();
});

it('preserves execution and close errors when both cleanup owners encounter failure', function (): void {
    $failure = new RuntimeException('infrastructure');
    $closeFailure = new LogicException('cleanup');
    $receiver = new ObservedReceiver($failure, $closeFailure);
    $fixture = new QueueFixture();
    $session = new WorkerSession($receiver, $fixture->codec, new CallbackHandler(static function (): void {
    }), new NoRetryPolicy());
    $caught = null;
    try {
        (new WorkerLoop())->run(fn () => $session, new RunOptions(), new StopRequest());
    } catch (WorkerRunException $error) {
        $caught = $error;
    }
    expect($caught)->toBeInstanceOf(WorkerRunException::class)->and($caught->closeError)->toBe($closeFailure)
        ->and($caught->getPrevious())->toBe($caught->runError)
        ->and($caught->runError)->toBeInstanceOf(ProcessingException::class)
        ->and($caught->runError->infrastructureError)->toBe($failure)->and($caught->runError->closeError)->toBe($closeFailure)
        ->and($receiver->polls)->toBe(1)->and($receiver->closed)->toBeTrue();
});

it('propagates a close failure on an otherwise normal idle exit', function (): void {
    $failure = new RuntimeException('cleanup');
    $receiver = new ObservedReceiver(closeError: $failure);
    $fixture = new QueueFixture();
    $session = new WorkerSession($receiver, $fixture->codec, new CallbackHandler(static function (): void {
    }), new NoRetryPolicy());
    $caught = null;
    try {
        (new WorkerLoop())->run(fn () => $session, new RunOptions(stopWhenEmpty: true), new StopRequest());
    } catch (Throwable $error) {
        $caught = $error;
    }
    expect($caught)->toBe($failure)->and($receiver->closed)->toBeTrue();
});

it('rejects invalid limit settings instead of overflowing or silently disabling them', function (array $settings): void {
    expect(fn () => new RunOptions(...$settings))->toThrow(InvalidArgumentException::class);
})->with([
    [['maxMessages' => -1]], [['maxRuntimeMilliseconds' => -1]], [['maxMemoryBytes' => -1]],
    [['idleWaitMilliseconds' => 0]], [['idleWaitMilliseconds' => PHP_INT_MAX]], [['maxRuntimeMilliseconds' => PHP_INT_MAX]],
]);

it('accepts the exact idle and runtime boundaries without rounding', function (): void {
    $maximum = intdiv(PHP_INT_MAX, 1_000_000);
    $options = new RunOptions(maxRuntimeMilliseconds: $maximum, idleWaitMilliseconds: $maximum);

    expect((new RunOptions())->idleWaitMilliseconds)->toBe(1_000)
        ->and((new RunOptions(idleWaitMilliseconds: 1))->idleWaitMilliseconds)->toBe(1)
        ->and($options->idleWaitMilliseconds)->toBe($maximum)
        ->and($options->maxRuntimeMilliseconds)->toBe($maximum)
        ->and(fn () => new RunOptions(idleWaitMilliseconds: $maximum + 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RunOptions(maxRuntimeMilliseconds: $maximum + 1))->toThrow(InvalidArgumentException::class);
});

it('rejects a broken clock and closes the opened session only once', function (): void {
    $runtime = new ControlledRuntime();
    $runtime->now = 1_000_000;
    $receiver = new ObservedReceiver();
    $fixture = new QueueFixture();
    $session = new WorkerSession($receiver, $fixture->codec, new CallbackHandler(static function (): void {
    }), new NoRetryPolicy());
    $open = static function () use ($session, $runtime): WorkerSession {
        $runtime->now = 0;
        return $session;
    };

    expect(fn () => (new WorkerLoop($runtime))->run($open, new RunOptions(maxRuntimeMilliseconds: 10), new StopRequest()))
        ->toThrow(RuntimeException::class, 'monotonic clock contract')
        ->and($receiver->polls)->toBe(0);
    $session->close();
    expect($receiver->closes)->toBe(1);
});

it('rejects negative run counters independently', function (): void {
    expect(fn () => new RunReport(-1, StopReason::Requested, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RunReport(0, StopReason::Requested, -1))->toThrow(InvalidArgumentException::class);
});
