<?php

declare(strict_types=1);

use Componenta\Queue\Console\Command\WorkCommand;
use Componenta\Queue\Console\Tests\Support\QueueFixture;
use Componenta\Queue\Console\WorkerSession;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

beforeEach(function (): void {
    if (!function_exists('pcntl_signal') || !function_exists('posix_kill')) {
        $this->markTestSkipped('Requires POSIX process signals.');
    }
});

/** @param Closure(object):void $listener */
function queueConsoleEventApplication(WorkCommand $command, Closure $listener): Application
{
    $application = new Application('queue-events-test');
    $application->setAutoExit(false);
    $application->addCommand($command);
    $application->setDispatcher(new class ($listener) implements EventDispatcherInterface {
        /** @param Closure(object):void $listener */
        public function __construct(private readonly Closure $listener)
        {
        }

        public function dispatch(object $event, ?string $eventName = null): object
        {
            ($this->listener)($event);
            return $event;
        }
    });
    return $application;
}

it('does not carry a signal from an application event into the next invocation', function (string $phase): void {
    $fixture = new QueueFixture();
    $opens = 0;
    $command = new WorkCommand(function () use ($fixture, &$opens): WorkerSession {
        ++$opens;
        return $fixture->session(static function (): void {
        });
    });
    $signalled = false;
    $application = queueConsoleEventApplication($command, static function (object $event) use ($phase, &$signalled): void {
        if ($signalled) {
            return;
        }
        if ($phase === 'disabled command' && $event instanceof ConsoleCommandEvent) {
            $signalled = true;
            posix_kill(getmypid(), SIGTERM);
            $event->disableCommand();
        } elseif ($phase === 'error listener' && $event instanceof ConsoleErrorEvent) {
            $signalled = true;
            posix_kill(getmypid(), SIGTERM);
        }
    });
    $valid = ['command' => 'queue:work', 'queue' => 'orders', '--stop-when-empty' => true];
    $first = $phase === 'disabled command' ? $valid : ['command' => 'queue:work'];

    expect($application->run(new ArrayInput($first), new BufferedOutput()))->toBe($phase === 'disabled command' ? 113 : 1)
        ->and($signalled)->toBeTrue()
        ->and($opens)->toBe(0);
    $output = new BufferedOutput();
    $code = $application->run(new ArrayInput($valid), $output);

    expect($code)->toBe(0)
        ->and($opens)->toBe(1)
        ->and(json_decode($output->fetch(), true, 16, JSON_THROW_ON_ERROR)['stoppedBecause'])->toBe('empty_poll');
})->with(['disabled command', 'error listener']);

it('honors a signal from the current application command event before opening a worker', function (): void {
    $opens = 0;
    $command = new WorkCommand(static function () use (&$opens): never {
        ++$opens;
        throw new LogicException('An early stop must not open a worker.');
    });
    $application = queueConsoleEventApplication($command, static function (object $event): void {
        if ($event instanceof ConsoleCommandEvent) {
            posix_kill(getmypid(), SIGTERM);
        }
    });
    $output = new BufferedOutput();

    $code = $application->run(new ArrayInput(['command' => 'queue:work', 'queue' => 'orders']), $output);

    expect($code)->toBe(0)->and($opens)->toBe(0)
        ->and(json_decode($output->fetch(), true, 16, JSON_THROW_ON_ERROR)['stoppedBecause'])->toBe('requested');
});

it('preserves a requested stop when signal subscriptions are inspected during handling', function (): void {
    $fixture = new QueueFixture();
    $fixture->publish('first');
    $fixture->publish('second');
    $handled = [];
    $command = new WorkCommand(function () use ($fixture, &$command, &$handled): WorkerSession {
        return $fixture->session(static function ($message) use (&$command, &$handled): void {
            $handled[] = $message->id;
            posix_kill(getmypid(), SIGTERM);
            $command->getSubscribedSignals();
        });
    });
    $application = new Application('queue-events-test');
    $application->setAutoExit(false);
    $application->addCommand($command);
    $output = new BufferedOutput();

    $code = $application->run(new ArrayInput(['command' => 'queue:work', 'queue' => 'orders', '--max-messages' => '2']), $output);
    $report = json_decode($output->fetch(), true, 16, JSON_THROW_ON_ERROR);

    expect($code)->toBe(0)->and($handled)->toBe(['first'])
        ->and($report['processed'])->toBe(1)->and($report['stoppedBecause'])->toBe('requested')
        ->and($fixture->queue->failures()->page(new \Componenta\Queue\FailureQuery(1))->items)->toBe([]);
});
