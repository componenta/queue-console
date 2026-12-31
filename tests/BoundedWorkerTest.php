<?php

declare(strict_types=1);

use Componenta\Queue\Console\Command\WorkCommand;
use Componenta\Queue\Console\Tests\Support\ControlledRuntime;
use Componenta\Queue\Console\Tests\Support\QueueFixture;
use Componenta\Queue\Console\WorkerLoop;
use Componenta\Queue\Console\WorkerSession;
use Symfony\Component\Console\Tester\CommandTester;

it('preserves the prior code for unrelated signals and advertises only supported stop signals', function (): void {
    $command = new WorkCommand(static fn () => throw new LogicException('Unexpected open.'));
    $signals = function_exists('pcntl_signal')
        ? [SIGTERM, SIGINT]
        : [];

    expect($command->getSubscribedSignals())->toBe($signals)
        ->and($command->handleSignal(0))->toBe(0)
        ->and($command->handleSignal(0, 17))->toBe(17)
        ->and($command->handleSignal(0, false))->toBeFalse();
    foreach ($signals as $signal) {
        expect($command->handleSignal($signal, 17))->toBeFalse();
    }
});


it('ends at the exact worker budget after opening and polling an idle queue', function (): void {
    $fixture = new QueueFixture();
    $runtime = new ControlledRuntime();
    $runtime->now = 7_000_000;
    $command = new WorkCommand(static function () use ($fixture, $runtime): WorkerSession {
        $runtime->now += 2_000_000;
        return $fixture->session(static fn () => throw new LogicException('Empty queue.'));
    }, new WorkerLoop($runtime));
    $tester = new CommandTester($command);

    expect($tester->execute(['queue' => 'orders', '--max-runtime-ms' => '6', '--idle-wait-ms' => '3']))->toBe(0)
        ->and(json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR))
        ->toBe(['processed' => 0, 'stoppedBecause' => 'runtime_limit', 'elapsedMilliseconds' => 6])
        ->and($runtime->sleeps)->toBe([3_000, 1_000]);
});

it('enforces a delivery or memory limit before a second poll', function (array $limits, string $reason): void {
    $fixture = new QueueFixture();
    $fixture->publish('first');
    $fixture->publish('second');
    $seen = [];
    $runtime = new ControlledRuntime();
    $command = new WorkCommand(static function () use ($fixture, $runtime, &$seen): WorkerSession {
        return $fixture->session(static function ($message) use (&$seen, $runtime): void {
            $seen[] = $message->id;
            $runtime->memory = 200;
        });
    }, new WorkerLoop($runtime));

    $tester = new CommandTester($command);
    expect($tester->execute(['queue' => 'orders', '--stop-when-empty' => true] + $limits))->toBe(0)
        ->and(json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR))
        ->toBe(['processed' => 1, 'stoppedBecause' => $reason, 'elapsedMilliseconds' => 0])
        ->and($seen)->toBe(['first']);
})->with([
    'one delivery' => [['--max-messages' => '1'], 'message_limit'],
    'allocated memory' => [['--memory-limit-bytes' => '200'], 'memory_limit'],
]);

it('closes the untouched session if opening consumes the entire worker budget', function (): void {
    $fixture = new QueueFixture();
    $fixture->publish('still-pending');
    $runtime = new ControlledRuntime();
    $session = $fixture->session(static fn () => throw new LogicException('Deadline reached.'));
    $command = new WorkCommand(static function () use ($session, $runtime): WorkerSession {
        $runtime->now += 1_000_000;
        return $session;
    }, new WorkerLoop($runtime));

    $tester = new CommandTester($command);
    expect($tester->execute(['queue' => 'orders', '--max-runtime-ms' => '1']))->toBe(0)
        ->and(json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR))
        ->toBe(['processed' => 0, 'stoppedBecause' => 'runtime_limit', 'elapsedMilliseconds' => 1])
        ->and(fn () => $session->processOne())->toThrow(\Componenta\Queue\Exception\ReceiverClosedException::class)
        ->and($fixture->queue->receiver()->receive()?->metadata()->deliveryCount)->toBe(1);
});
