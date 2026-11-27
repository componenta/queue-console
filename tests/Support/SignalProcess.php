<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Tests\Support;

final class SignalProcess
{
    private $process;
    private array $pipes = [];
    private int $pid;

    public function __construct(string $mode)
    {
        $this->process = proc_open(
            [PHP_BINARY, __DIR__ . '/signal-worker.php', $mode],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes
        );
        if (!is_resource($this->process)) {
            throw new \RuntimeException('Could not start the isolated signal test process.');
        }
        $this->pid = proc_get_status($this->process)['pid'];
    }

    public function read(): array
    {
        stream_set_timeout($this->pipes[1], 4);
        $line = fgets($this->pipes[1]);
        if ($line === false) {
            stream_set_blocking($this->pipes[2], false);
            throw new \RuntimeException('The worker did not reach the expected barrier: ' . stream_get_contents($this->pipes[2]));
        }
        return json_decode($line, true, 16, JSON_THROW_ON_ERROR);
    }

    public function signal(int $signal): void
    {
        if (!posix_kill($this->pid, $signal)) {
            throw new \RuntimeException('Could not signal the owned test worker.');
        }
    }

    public function command(string $command): void
    {
        if (fwrite($this->pipes[0], $command . "\n") === false) {
            throw new \RuntimeException('Could not release the child barrier.');
        }
        fflush($this->pipes[0]);
    }

    public function finish(): int
    {
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        return proc_close($this->process);
    }

    public function __destruct()
    {
        if (!is_resource($this->process)) {
            return;
        }
        if (proc_get_status($this->process)['running']) {
            proc_terminate($this->process, 9);
        }
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($this->process);
    }
}
