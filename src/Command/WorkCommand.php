<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Command;

use Componenta\Queue\Console\Internal\CommandOutput;
use Componenta\Queue\Console\Internal\InputValues;
use Componenta\Queue\Console\RunOptions;
use Componenta\Queue\Console\StopRequest;
use Componenta\Queue\Console\WorkerLoop;
use Componenta\Queue\Console\WorkerSession;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\SignalRegistry\SignalRegistry;

#[AsCommand(name: 'queue:work', description: 'Process queue deliveries with graceful shutdown and explicit process limits')]
final class WorkCommand extends Command implements SignalableCommandInterface
{
    private StopRequest $stop;
    private bool $running = false;

    /** @param \Closure(string):WorkerSession $workers */
    public function __construct(private readonly \Closure $workers, private readonly WorkerLoop $loop = new WorkerLoop())
    {
        $this->stop = new StopRequest();
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('queue', InputArgument::REQUIRED, 'Configured queue name')
            ->addOption('max-messages', null, InputOption::VALUE_REQUIRED, 'Completed deliveries before stopping; omitted is unlimited, 0 does not open a session')
            ->addOption('max-runtime-ms', null, InputOption::VALUE_REQUIRED, 'Monotonic runtime in milliseconds; omitted is unlimited, 0 stops immediately')
            ->addOption('memory-limit-bytes', null, InputOption::VALUE_REQUIRED, 'Allocated PHP memory ceiling in bytes; omitted is unlimited, 0 stops immediately')
            ->addOption('idle-wait-ms', null, InputOption::VALUE_REQUIRED, 'Positive delay between idle polls; interrupted by stop requests', '1000')
            ->addOption('stop-when-empty', null, InputOption::VALUE_NONE, 'Stop after one idle poll; this does not assert global queue emptiness');
    }

    public function run(InputInterface $input, OutputInterface $output): int
    {
        $this->running = true;
        try {
            return parent::run($input, $output);
        } finally {
            // Symfony can fail binding or validation before execute() is reached.
            $this->stop = new StopRequest();
            $this->running = false;
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return CommandOutput::execute($output, function () use ($input): array {
            $name = InputValues::text($input->getArgument('queue'));
            $options = new RunOptions(
                maxMessages: InputValues::optionalInteger($input->getOption('max-messages')),
                maxRuntimeMilliseconds: InputValues::optionalInteger($input->getOption('max-runtime-ms')),
                maxMemoryBytes: InputValues::optionalInteger($input->getOption('memory-limit-bytes')),
                idleWaitMilliseconds: InputValues::integer($input->getOption('idle-wait-ms'), 1, RunOptions::MAX_MILLISECONDS),
                stopWhenEmpty: InputValues::flag($input->getOption('stop-when-empty')),
            );
            $phpTimeLimit = (int) ini_get('max_execution_time');
            if ($phpTimeLimit > 0 && !set_time_limit(0)) {
                throw new \RuntimeException('Unable to suspend the PHP execution time limit for the worker.');
            }

            try {
                $report = $this->loop->run(fn (): WorkerSession => ($this->workers)($name), $options, $this->stop);
            } finally {
                if ($phpTimeLimit > 0) {
                    set_time_limit($phpTimeLimit);
                }
            }
            return ['processed' => $report->processed, 'stoppedBecause' => $report->reason->value, 'elapsedMilliseconds' => $report->elapsedMilliseconds];
        });
    }

    /** @return list<int> */
    public function getSubscribedSignals(): array
    {
        if (!$this->running) {
            // Symfony subscribes before events that may skip run() or handle its errors.
            $this->stop = new StopRequest();
        }
        if (!SignalRegistry::isSupported() || !\defined('SIGTERM') || !\defined('SIGINT')) {
            return [];
        }

        return [SIGTERM, SIGINT];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        if ((\defined('SIGTERM') && $signal === SIGTERM) || (\defined('SIGINT') && $signal === SIGINT)) {
            $this->stop->request();
            return false;
        }
        return $previousExitCode;
    }
}
