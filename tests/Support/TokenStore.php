<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Tests\Support;

use Componenta\Queue\CountAccuracy;
use Componenta\Queue\DeliveryMetadata;
use Componenta\Queue\FailedMessage;
use Componenta\Queue\FailedMessageStoreInterface;
use Componenta\Queue\FailureDetails;
use Componenta\Queue\FailurePage;
use Componenta\Queue\FailureQuery;
use Componenta\Queue\FailureReason;
use Componenta\Queue\FailureStatus;
use Componenta\Queue\FailureSummary;
use Componenta\Queue\RawMessage;

/** Records the opaque tokens crossing the administrative store boundary. */
final class TokenStore implements FailedMessageStoreInterface
{
    public const string FAILURE_ID = "failure:\n42";
    public const string CURSOR = "cursor:\tpage-two";

    /** @var list<array{string, ?string}> */
    public array $calls = [];
    private readonly FailedMessage $failure;

    public function __construct()
    {
        $at = new \DateTimeImmutable('2026-11-27T12:00:00Z');
        $this->failure = new FailedMessage(
            new FailureSummary(self::FAILURE_ID, 'orders', 'message-one', $at, FailureReason::Handler, FailureStatus::Pending),
            new RawMessage('private body'),
            new DeliveryMetadata('orders', 0, 1, CountAccuracy::Exact, $at),
            new FailureDetails(FailureReason::Handler),
        );
    }

    public function find(string $failureId): ?FailedMessage
    {
        $this->calls[] = ['find', $failureId];
        return $failureId === self::FAILURE_ID ? $this->failure : null;
    }

    public function page(FailureQuery $query): FailurePage
    {
        $this->calls[] = ['page', $query->cursor];
        return $query->cursor === null
            ? new FailurePage([$this->failure->summary], self::CURSOR)
            : new FailurePage([]);
    }

    public function redrive(string $failureId, int $delayMilliseconds = 0): void
    {
        $this->calls[] = ['redrive', $failureId];
    }

    public function discard(string $failureId): void
    {
        $this->calls[] = ['discard', $failureId];
    }
}
