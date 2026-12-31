<?php

declare(strict_types=1);

use Componenta\Queue\Console\Command\FailureDiscardCommand;
use Componenta\Queue\Console\Command\FailureListCommand;
use Componenta\Queue\Console\Command\FailureRedriveCommand;
use Componenta\Queue\Console\Command\FailureShowCommand;
use Componenta\Queue\Console\Command\WorkCommand;
use Componenta\Queue\Console\Exception\WorkerRunException;
use Componenta\Queue\Console\Tests\Support\QueueFixture;
use Componenta\Queue\Exception\ProcessingException;
use Componenta\Queue\FailureDetails;
use Componenta\Queue\FailureQuery;
use Componenta\Queue\FailureReason;
use Componenta\Queue\FailureStatus;
use Componenta\Queue\Console\WorkerSession;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

it('does not carry a signal into a later invocation when input validation aborts before execution', function (): void {
    if (!function_exists('pcntl_signal') || !function_exists('posix_kill')) {
        $this->markTestSkipped('Requires POSIX process signals.');
    }

    $fixture = new QueueFixture();
    $opens = 0;
    $command = new WorkCommand(function () use ($fixture, &$opens): WorkerSession {
        ++$opens;
        return $fixture->session(static function (): void {
        });
    });
    $application = new Application('queue-test');
    $application->setAutoExit(false);
    $application->addCommand($command);
    $invalid = new class (['command' => 'queue:work']) extends ArrayInput {
        public function validate(): void
        {
            posix_kill(getmypid(), SIGTERM);
            parent::validate();
        }
    };

    expect($application->run($invalid, new BufferedOutput()))->toBe(1);
    $output = new BufferedOutput();
    $code = $application->run(new ArrayInput([
        'command' => 'queue:work', 'queue' => 'orders', '--stop-when-empty' => true,
    ]), $output);

    expect($code)->toBe(0)
        ->and($opens)->toBe(1)
        ->and(json_decode($output->fetch(), true, 16, JSON_THROW_ON_ERROR)['stoppedBecause'])->toBe('empty_poll');
});

it('describes every command through actual list and help without resolving queue services', function (): void {
    $calls = 0;
    $factory = function (string $name) use (&$calls): never {
        ++$calls;
        throw new RuntimeException('No connection is permitted for metadata.');
    };
    $application = new Application('queue-test');
    $application->setAutoExit(false);
    foreach ([new WorkCommand($factory), new FailureListCommand($factory), new FailureShowCommand($factory), new FailureRedriveCommand($factory), new FailureDiscardCommand($factory)] as $command) {
        $application->addCommand($command);
    }
    $tester = new ApplicationTester($application);
    expect($tester->run(['command' => 'list']))->toBe(0);
    expect($tester->getDisplay())->toContain('queue:work', 'queue:failed:list', 'queue:failed:show', 'queue:failed:redrive', 'queue:failed:discard');
    foreach (['queue:work', 'queue:failed:list', 'queue:failed:show', 'queue:failed:redrive', 'queue:failed:discard'] as $name) {
        expect($tester->run(['command' => $name, '--help' => true]))->toBe(0);
    }
    expect($calls)->toBe(0);
});

it('runs a configured queue through Symfony with the available native signals', function (): void {
    $fixture = new QueueFixture();
    $fixture->publish('first');
    $handled = [];
    $selectedQueue = null;
    $command = new WorkCommand(function (string $queue) use ($fixture, &$handled, &$selectedQueue): WorkerSession {
        $selectedQueue = $queue;
        return $fixture->session(static function ($message) use (&$handled): void {
            $handled[] = $message->id;
        });
    });
    $application = new Application('queue-test');
    $application->setAutoExit(false);
    $application->addCommand($command);
    $tester = new ApplicationTester($application);
    $signals = function_exists('pcntl_signal') ? [SIGTERM, SIGINT] : [];

    expect($command->getSubscribedSignals())->toBe($signals)
        ->and($tester->run(['command' => 'queue:work', 'queue' => 'orders', '--max-messages' => '1']))->toBe(0)
        ->and($selectedQueue)->toBe('orders')
        ->and($handled)->toBe(['first'])
        ->and(json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR)['stoppedBecause'])->toBe('message_limit');
});

it('temporarily suspends the PHP execution time limit and restores it on exit', function (bool $factoryFails): void {
    $originalLimit = (int) ini_get('max_execution_time');
    $fixture = new QueueFixture();
    $fixture->publish('first');
    $seenLimit = null;
    $command = new WorkCommand(function () use ($fixture, $factoryFails, &$seenLimit): WorkerSession {
        $seenLimit = ini_get('max_execution_time');
        if ($factoryFails) {
            throw new RuntimeException('Session opening failed.');
        }
        return $fixture->session(static function (): void {
        });
    });

    try {
        expect(set_time_limit(23))->toBeTrue();
        $tester = new CommandTester($command);
        expect($tester->execute(['queue' => 'orders', '--max-messages' => '1']))->toBe($factoryFails ? 1 : 0)
            ->and($seenLimit)->toBe('0')
            ->and(ini_get('max_execution_time'))->toBe('23');
    } finally {
        set_time_limit($originalLimit);
    }
})->with(['normal exit' => [false], 'factory failure' => [true]]);

it('rejects overflowing worker input before lazy composition', function (): void {
    $calls = 0;
    $command = new WorkCommand(function () use (&$calls): never {
        ++$calls;
        throw new RuntimeException('Unexpected open.');
    });
    $tester = new CommandTester($command);
    expect($tester->execute(['queue' => 'orders', '--max-messages' => (string) PHP_INT_MAX . '0']))->toBe(2);
    expect($calls)->toBe(0);
});

it('lists bounded failure summaries and omits stored payload and diagnostics by default', function (): void {
    $fixture = new QueueFixture();
    foreach (['one', 'two'] as $id) {
        $fixture->publish($id);
        $fixture->queue->receiver()->receive()->fail(new FailureDetails(FailureReason::Handler, 'DomainException', 'private exception text'));
    }
    $tester = new CommandTester(new FailureListCommand(fn () => $fixture->queue->failures()));
    expect($tester->execute(['queue' => 'orders', '--limit' => '1']))->toBe(0);
    $result = json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
    expect($result['items'])->toHaveCount(1)->and($result['items'][0]['messageId'])->toBe('one')
        ->and($result['nextCursor'])->toBeString();
    expect($tester->getDisplay())->not->toContain('sensitive body', 'private exception text', 'bodyBase64');

    $id = $fixture->queue->failures()->page(new FailureQuery(1))->items[0]->failureId;
    $show = new CommandTester(new FailureShowCommand(fn () => $fixture->queue->failures()));
    expect($show->execute(['queue' => 'orders', 'failure-id' => $id]))->toBe(0);
    expect($show->getDisplay())->not->toContain('sensitive body', 'private exception text', 'bodyBase64');
});

it('accepts decimal zero spellings as a no-work limit', function (): void {
    $calls = 0;
    $tester = new CommandTester(new WorkCommand(function () use (&$calls): never {
        ++$calls;
        throw new RuntimeException('Must stay lazy.');
    }));
    expect($tester->execute(['queue' => 'orders', '--max-messages' => '000']))->toBe(0);
    expect($calls)->toBe(0)->and(json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR)['processed'])->toBe(0);
});

it('rejects invalid numeric options before opening any services', function (string $option, string $value): void {
    $calls = 0;
    $tester = new CommandTester(new WorkCommand(function () use (&$calls): never {
        ++$calls;
        throw new RuntimeException('Unexpected open.');
    }));
    expect($tester->execute(['queue' => 'orders', $option => $value]))->toBe(2);
    expect($calls)->toBe(0);
})->with([
    ['--max-messages', '-1'], ['--max-messages', '1e2'], ['--max-messages', '1.5'],
    ['--max-runtime-ms', (string) PHP_INT_MAX], ['--idle-wait-ms', '0'], ['--memory-limit-bytes', '-1'],
]);

it('validates page bounds and status before resolving a failed-message store', function (array $options): void {
    $calls = 0;
    $tester = new CommandTester(new FailureListCommand(function () use (&$calls): never {
        ++$calls;
        throw new RuntimeException('Unexpected open.');
    }));
    expect($tester->execute(['queue' => 'orders'] + $options))->toBe(2);
    expect($calls)->toBe(0);
})->with([
    [['--limit' => '0']], [['--limit' => '501']], [['--status' => 'unknown']],
]);

it('shows only the explicitly requested bounded body and diagnostic fields as escaped JSON', function (): void {
    $fixture = new QueueFixture();
    $fixture->publish('<error>one</error>');
    $raw = $fixture->queue->receiver()->receive();
    $original = $raw->raw()->body;
    $headerCount = count($raw->raw()->headers->values);
    $raw->fail(new FailureDetails(FailureReason::Handler, 'DomainException', "<error>private</error>\x1b[31m"));
    $id = $fixture->queue->failures()->page(new FailureQuery(1))->items[0]->failureId;
    $tester = new CommandTester(new FailureShowCommand(fn () => $fixture->queue->failures()));
    expect($tester->execute(['queue' => 'orders', 'failure-id' => $id, '--include-body' => true, '--body-limit-bytes' => '8', '--include-diagnostics' => true], ['decorated' => true]))->toBe(0);
    $output = $tester->getDisplay();
    $data = json_decode($output, true, 16, JSON_THROW_ON_ERROR);
    expect(base64_decode($data['bodyBase64'], true))->toBe(substr($original, 0, 8))
        ->and($data['bodyTruncated'])->toBeTrue()->and($data['diagnostics']['description'])->toBe("<error>private</error>\x1b[31m")
        ->and($data['diagnostics']['exceptionType'])->toBe('DomainException')
        ->and($data['summary'])->toBe([
            'failureId' => $id,
            'source' => 'orders',
            'messageId' => '<error>one</error>',
            'failedAt' => '2026-11-27T12:00:00.000000+00:00',
            'reason' => FailureReason::Handler->value,
            'status' => FailureStatus::Pending->value,
        ])
        ->and($data['delivery'])->toBe([
            'retryCount' => 0,
            'deliveryCount' => 1,
            'countAccuracy' => \Componenta\Queue\CountAccuracy::Exact->value,
            'receivedAt' => '2026-11-27T12:00:00.000000+00:00',
        ])
        ->and($data['rawBodyBytes'])->toBe(strlen($original))
        ->and($data['rawHeaderCount'])->toBe($headerCount);
    expect($tester->execute([
        'queue' => 'orders',
        'failure-id' => $id,
        '--include-body' => true,
        '--body-limit-bytes' => (string) strlen($original),
    ]))->toBe(0);
    $complete = json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
    expect($complete['bodyTruncated'])->toBeFalse()
        ->and($complete['bodyBase64'])->toBe(base64_encode($original))
        ->and($complete)->not->toHaveKey('diagnostics');

    expect($output)->not->toContain("\x1b")->toContain('\\u001b', '<error>private</error>');
});

it('continues a bounded page with the same filter and rejects a changed cursor scope', function (): void {
    $fixture = new QueueFixture();
    foreach (['one', 'two'] as $id) {
        $fixture->publish($id);
        $fixture->queue->receiver()->receive()->fail(new FailureDetails(FailureReason::Handler));
    }
    $tester = new CommandTester(new FailureListCommand(fn () => $fixture->queue->failures()));
    expect($tester->execute(['queue' => 'orders', '--limit' => '1', '--status' => 'pending']))->toBe(0);
    $page = json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
    expect($tester->execute(['queue' => 'orders', '--limit' => '1', '--status' => 'pending', '--cursor' => $page['nextCursor']]))->toBe(0);
    $last = json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
    expect($last['items'][0]['messageId'])->toBe('two')->and($last['nextCursor'])->toBeNull();
    expect($tester->execute(['queue' => 'orders', '--limit' => '1', '--status' => 'discarded', '--cursor' => $page['nextCursor']]))->toBe(2);
});

it('redrives exactly the requested failure and exposes conflicts without cancelling its new run', function (): void {
    $fixture = new QueueFixture();
    $fixture->publish('one');
    $fixture->queue->receiver()->receive()->fail(new FailureDetails(FailureReason::Handler));
    $id = $fixture->queue->failures()->page(new FailureQuery(1))->items[0]->failureId;
    $redrive = new CommandTester(new FailureRedriveCommand(fn () => $fixture->queue->failures()));
    $input = ['queue' => 'orders', 'failure-id' => $id, '--delay-ms' => '0'];
    expect($redrive->execute($input))->toBe(0)->and($redrive->execute($input))->toBe(0);
    expect(json_decode($redrive->getDisplay(), true, 16, JSON_THROW_ON_ERROR))
        ->toBe(['failureId' => $id, 'status' => 'redriven', 'delayMilliseconds' => 0]);
    expect($redrive->execute(array_replace($input, ['--delay-ms' => '1'])))->toBe(1);
    expect($redrive->getDisplay())->toContain('FailureStateConflictException')->not->toContain('"status":"redriven"');
    $discard = new CommandTester(new FailureDiscardCommand(fn () => $fixture->queue->failures()));
    expect($discard->execute(['queue' => 'orders', 'failure-id' => $id]))->toBe(1);
    $receiver = $fixture->queue->receiver();
    $delivery = $receiver->receive();
    expect($fixture->codec->decode($delivery->raw())->id)->toBe('one')->and($delivery->metadata()->deliveryCount)->toBe(1);
    $delivery->acknowledge();
    expect($receiver->receive())->toBeNull();
});

it('discards one pending failure idempotently and reports missing inspection as failure', function (): void {
    $fixture = new QueueFixture();
    $fixture->publish('one');
    $fixture->queue->receiver()->receive()->fail(new FailureDetails(FailureReason::Handler));
    $id = $fixture->queue->failures()->page(new FailureQuery(1))->items[0]->failureId;
    $tester = new CommandTester(new FailureDiscardCommand(fn () => $fixture->queue->failures()));
    expect($tester->execute(['queue' => 'orders', 'failure-id' => $id]))->toBe(0)
        ->and($tester->execute(['queue' => 'orders', 'failure-id' => $id]))->toBe(0)
        ->and(json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR))->toBe(['failureId' => $id, 'status' => 'discarded'])
        ->and($fixture->queue->failures()->find($id)->summary->status)->toBe(FailureStatus::Discarded)
        ->and($fixture->queue->receiver()->receive())->toBeNull();
    $show = new CommandTester(new FailureShowCommand(fn () => $fixture->queue->failures()));
    expect($show->execute(['queue' => 'orders', 'failure-id' => 'missing']))->toBe(1);
    expect($show->getDisplay())->toContain('FailureNotFoundException');
});

it('reports infrastructure and close classes without leaking their stored messages or traces', function (): void {
    $fixture = new QueueFixture();
    $receiver = new \Componenta\Queue\Console\Tests\Support\ObservedReceiver(
        new \Componenta\Queue\Exception\IndeterminateOperationException('secret connection details'),
        new LogicException('secret cleanup detail'),
    );
    $session = new WorkerSession($receiver, $fixture->codec, new \Componenta\Queue\Handler\CallbackHandler(static function (): void {
    }), new \Componenta\Queue\Retry\NoRetryPolicy());
    $tester = new CommandTester(new WorkCommand(fn () => $session));
    expect($tester->execute(['queue' => 'orders']))->toBe(1);
    $output = $tester->getDisplay();
    expect($output)->toContain('IndeterminateOperationException', 'indeterminate', 'LogicException')
        ->not->toContain('secret connection details', 'secret cleanup detail', '"processed"');
    expect($receiver->polls)->toBe(1)->and($receiver->closed)->toBeTrue();
});

it('writes nested worker errors only to stderr and stops expanding causes at depth three', function (): void {
    $hidden = new ProcessingException(new DomainException('private'), new RuntimeException('private'));
    $leaf = new ProcessingException($hidden, $hidden, $hidden);
    $nested = new ProcessingException($leaf, $leaf, $leaf);
    $failure = new WorkerRunException($nested, $nested);
    $tester = new CommandTester(new WorkCommand(static fn () => throw $failure));

    expect($tester->execute(['queue' => 'orders'], ['capture_stderr_separately' => true]))->toBe(1)
        ->and($tester->getDisplay())->toBe('');

    $details = [
        'type' => ProcessingException::class,
        'infrastructureError' => ['type' => ProcessingException::class],
        'processingError' => ['type' => ProcessingException::class],
        'closeError' => ['type' => ProcessingException::class],
    ];
    $group = [
        'type' => ProcessingException::class,
        'infrastructureError' => $details,
        'processingError' => $details,
        'closeError' => $details,
    ];
    expect(json_decode($tester->getErrorOutput(), true, 16, JSON_THROW_ON_ERROR))->toBe([
        'error' => ['type' => WorkerRunException::class, 'runError' => $group, 'closeError' => $group],
    ]);
});

it('rejects unusable worker input before opening a queue', function (array $input): void {
    $calls = 0;
    $tester = new CommandTester(new WorkCommand(static function () use (&$calls): never {
        ++$calls;
        throw new LogicException('Unexpected open.');
    }));

    expect($tester->execute($input + ['queue' => 'orders']))->toBe(2)
        ->and($calls)->toBe(0);
})->with([
    'empty queue' => [['queue' => '']],
    'invalid UTF-8' => [['queue' => "jobs\xff"]],
    'line break' => [['queue' => "jobs\nworker"]],
    'non-boolean flag' => [['--stop-when-empty' => 'yes']],
    'zero wait' => [['--idle-wait-ms' => '0']],
]);

it('reports the memory ceiling without opening a native worker session', function (): void {
    $tester = new CommandTester(new WorkCommand(static fn () => throw new LogicException('Unexpected open.')));

    expect($tester->execute(['queue' => 'orders', '--memory-limit-bytes' => '1', '--idle-wait-ms' => '1']))->toBe(0);
    $report = json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
    expect($report['processed'])->toBe(0)
        ->and($report['stoppedBecause'])->toBe(\Componenta\Queue\Console\StopReason::MemoryLimit->value)
        ->and($report['elapsedMilliseconds'])->toBeInt()->toBeGreaterThanOrEqual(0);
});

it('accepts only a preview budget from one byte to one MiB', function (string $limit, int $code): void {
    $fixture = new QueueFixture();
    $fixture->publish('preview');
    $fixture->queue->receiver()->receive()->fail(new FailureDetails(FailureReason::Handler));
    $id = $fixture->queue->failures()->page(new FailureQuery(1))->items[0]->failureId;
    $tester = new CommandTester(new FailureShowCommand(fn () => $fixture->queue->failures()));

    expect($tester->execute(['queue' => 'orders', 'failure-id' => $id, '--body-limit-bytes' => $limit]))->toBe($code);
})->with([
    ['0', 2],
    ['1', 0],
    ['1048576', 0],
    ['1048577', 2],
]);

it('accepts the maximum failure page and keeps the response limited to summaries', function (): void {
    $fixture = new QueueFixture();
    $fixture->publish('one');
    $fixture->queue->receiver()->receive()->fail(new FailureDetails(FailureReason::Handler));
    $tester = new CommandTester(new FailureListCommand(fn () => $fixture->queue->failures()));

    expect($tester->execute(['queue' => 'orders', '--limit' => '500']))->toBe(0);
    $response = json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
    expect(array_keys($response['items'][0]))->toBe(['failureId', 'source', 'messageId', 'failedAt', 'reason', 'status'])
        ->and($response['nextCursor'])->toBeNull();
});
