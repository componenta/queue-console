<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Tests\Support;

use Componenta\Queue\Codec\JsonMessageCodec;
use Componenta\Queue\Console\WorkerSession;
use Componenta\Queue\Handler\CallbackHandler;
use Componenta\Queue\InMemory\InMemoryQueue;
use Componenta\Queue\Message;
use Componenta\Queue\MessageLimits;
use Componenta\Queue\MessageType;
use Componenta\Queue\Retry\NoRetryPolicy;
use Psr\Clock\ClockInterface;

final readonly class QueueFixture
{
    public JsonMessageCodec $codec;
    public InMemoryQueue $queue;

    public function __construct()
    {
        $this->codec = new JsonMessageCodec(new MessageLimits(1_000_000, 2_000_000, 4_096, 16));
        $clock = new class () implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-11-27T12:00:00Z');
            }
        };
        $this->queue = new InMemoryQueue('orders', $this->codec, $clock, 30_000, 10);
    }

    public function publish(string $id): void
    {
        $this->queue->publisher()->publish(new Message($id, new MessageType('test.work', 1), 'sensitive body'));
    }

    public function session(callable $handler): WorkerSession
    {
        return new WorkerSession($this->queue->receiver(), $this->codec, new CallbackHandler($handler), new NoRetryPolicy());
    }
}
