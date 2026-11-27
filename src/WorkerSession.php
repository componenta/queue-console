<?php

declare(strict_types=1);

namespace Componenta\Queue\Console;

use Componenta\Queue\Exception\ReceiverClosedException;
use Componenta\Queue\MessageCodecInterface;
use Componenta\Queue\MessageHandlerInterface;
use Componenta\Queue\ProcessingResult;
use Componenta\Queue\ReceiverInterface;
use Componenta\Queue\RetryPolicyInterface;
use Componenta\Queue\Worker;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** Owns a receiver and its matching core worker for one console run. */
final class WorkerSession
{
    private readonly Worker $worker;
    private bool $closed = false;

    public function __construct(
        private readonly ReceiverInterface $receiver,
        MessageCodecInterface $codec,
        MessageHandlerInterface $handler,
        RetryPolicyInterface $retryPolicy,
        LoggerInterface $logger = new NullLogger(),
    ) {
        $this->worker = new Worker($receiver, $codec, $handler, $retryPolicy, $logger);
    }

    public function processOne(): ProcessingResult
    {
        if ($this->closed) {
            throw new ReceiverClosedException('This console worker session is closed.');
        }
        return $this->worker->processOne(0);
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->receiver->close();
    }
}
