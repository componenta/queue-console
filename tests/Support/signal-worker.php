<?php

declare(strict_types=1);

use Componenta\Queue\Console\Command\WorkCommand;
use Componenta\Queue\Console\Tests\Support\QueueFixture;
use Componenta\Queue\Console\WorkerSession;
use Componenta\Queue\DeliveryInterface;
use Componenta\Queue\DeliveryMetadata;
use Componenta\Queue\FailureDetails;
use Componenta\Queue\Handler\CallbackHandler;
use Componenta\Queue\LeaseInterface;
use Componenta\Queue\RawMessage;
use Componenta\Queue\ReceiverInterface;
use Componenta\Queue\Retry\NoRetryPolicy;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$mode = $argv[1];
$emit = static function (string $event, array $data = []): void {
    fwrite(STDOUT, json_encode(['event' => $event] + $data, JSON_THROW_ON_ERROR) . "\n");
    fflush(STDOUT);
};
$barrier = static function () use ($emit): void {
    stream_set_blocking(STDIN, false);
    $deadline = hrtime(true) + 3_000_000_000;
    do {
        $line = fgets(STDIN);
        if ($line !== false) {
            if (trim($line) === 'check') {
                $emit('still_in_flight');
            }
            if (trim($line) === 'release') {
                return;
            }
        }
        if (hrtime(true) >= $deadline) {
            throw new RuntimeException('The parent did not release the test barrier.');
        }
        usleep(1_000);
    } while (true);
};

$fixture = new QueueFixture();
if ($mode !== 'idle') {
    $fixture->publish('first');
    $fixture->publish('second');
}
$receiver = new class ($fixture->queue->receiver(), $mode, $emit, $barrier) implements ReceiverInterface {
    private bool $closed = false;
    public function __construct(private ReceiverInterface $inner, private string $mode, private Closure $emit, private Closure $barrier)
    {
    }
    public function receive(int $waitMilliseconds = 0): ?DeliveryInterface
    {
        ($this->emit)('poll', ['wait' => $waitMilliseconds]);
        if ($this->mode === 'receive') {
            ($this->emit)('receiving');
            ($this->barrier)();
        }
        $delivery = $this->inner->receive($waitMilliseconds);
        if ($delivery === null) {
            ($this->emit)('idle');
            return null;
        }
        return new class ($delivery, $this->emit) implements DeliveryInterface {
            public function __construct(private DeliveryInterface $inner, private Closure $emit)
            {
            }
            public function raw(): RawMessage
            {
                return $this->inner->raw();
            }
            public function metadata(): DeliveryMetadata
            {
                return $this->inner->metadata();
            }
            public function lease(): ?LeaseInterface
            {
                return $this->inner->lease();
            }
            public function acknowledge(): void
            {
                $this->inner->acknowledge();
                ($this->emit)('acknowledged');
            }
            public function retry(int $delayMilliseconds): void
            {
                $this->inner->retry($delayMilliseconds);
                ($this->emit)('retried');
            }
            public function fail(FailureDetails $failure): void
            {
                $this->inner->fail($failure);
                ($this->emit)('failed');
            }
        };
    }
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->inner->close();
        ($this->emit)('closed');
    }
};
$handler = new CallbackHandler(static function ($message) use ($mode, $emit, $barrier): void {
    $emit('handling', ['id' => $message->id]);
    if ($mode === 'handler') {
        $barrier();
    }
    $emit('handler_returned');
});
$command = new WorkCommand(static function (string $queue) use ($fixture, $receiver, $handler, $emit): WorkerSession {
    $emit('opened', ['queue' => $queue]);
    return new WorkerSession($receiver, $fixture->codec, $handler, new NoRetryPolicy());
});
$application = new Application('signal-test');
$application->setAutoExit(false);
$application->addCommand($command);
$code = $application->run(new ArrayInput(['command' => 'queue:work', 'queue' => 'orders', '--max-runtime-ms' => '5000', '--idle-wait-ms' => '5000']));
$emit('exit', ['code' => $code]);
exit($code);
