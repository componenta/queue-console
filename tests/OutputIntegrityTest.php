<?php

declare(strict_types=1);

use Componenta\Queue\Console\Command\FailureListCommand;
use Componenta\Queue\FailedMessage;
use Componenta\Queue\FailedMessageStoreInterface;
use Componenta\Queue\FailurePage;
use Componenta\Queue\FailureQuery;
use Componenta\Queue\FailureReason;
use Componenta\Queue\FailureStatus;
use Componenta\Queue\FailureSummary;
use Symfony\Component\Console\Tester\CommandTester;

it('fails without substituting an opaque backend identifier that JSON cannot represent', function (string $field): void {
    $page = new FailurePage([
        new FailureSummary(
            $field === 'failure ID' ? "\xff" : 'failure-one',
            'orders',
            'message-one',
            new DateTimeImmutable('2026-11-27T12:00:00Z'),
            FailureReason::Handler,
            FailureStatus::Pending,
        ),
    ], $field === 'cursor' ? "\xff" : null);
    $store = new class ($page) implements FailedMessageStoreInterface {
        public function __construct(private FailurePage $response)
        {
        }
        public function find(string $failureId): ?FailedMessage
        {
            throw new LogicException('Only a page is requested.');
        }
        public function page(FailureQuery $query): FailurePage
        {
            return $this->response;
        }
        public function redrive(string $failureId, int $delayMilliseconds = 0): void
        {
            throw new LogicException('Listing must not redrive a failure.');
        }
        public function discard(string $failureId): void
        {
            throw new LogicException('Listing must not discard a failure.');
        }
    };
    $tester = new CommandTester(new FailureListCommand(fn () => $store));

    expect($tester->execute(['queue' => 'orders']))->toBe(1)
        ->and(json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR))->toBe([
            'error' => ['type' => JsonException::class],
        ]);
})->with(['failure ID', 'cursor']);

it('can report an error whose PHP class name is not valid UTF-8 without another encoding failure', function (): void {
    // PHP permits byte-oriented class names; keep the fixture source itself valid UTF-8.
    $type = 'QueueConsoleOutputInvalidUtf8_' . "\xff";
    eval('final class ' . $type . ' extends \\RuntimeException {}');
    $failure = new $type('Private exception detail.');
    $tester = new CommandTester(new FailureListCommand(static fn (): never => throw $failure));

    expect($tester->execute(['queue' => 'orders']))->toBe(1)
        ->and(json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR))->toBe([
            'error' => ['type' => Throwable::class],
        ]);
});
