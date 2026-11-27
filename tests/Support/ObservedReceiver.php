<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Tests\Support;

use Componenta\Queue\DeliveryInterface;
use Componenta\Queue\Exception\ReceiverClosedException;
use Componenta\Queue\ReceiverInterface;

final class ObservedReceiver implements ReceiverInterface
{
    public int $polls = 0;
    public int $closes = 0;
    public bool $closed = false;

    public function __construct(public ?\Throwable $receiveError = null, public ?\Throwable $closeError = null)
    {
    }

    public function receive(int $waitMilliseconds = 0): ?DeliveryInterface
    {
        if ($this->closed) {
            throw new ReceiverClosedException('closed');
        }
        ++$this->polls;
        if ($this->receiveError !== null) {
            throw $this->receiveError;
        }
        return null;
    }

    public function close(): void
    {
        ++$this->closes;
        $this->closed = true;
        if ($this->closeError !== null) {
            throw $this->closeError;
        }
    }
}
