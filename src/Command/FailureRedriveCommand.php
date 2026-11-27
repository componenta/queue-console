<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Command;

use Componenta\Queue\Console\Internal\CommandOutput;
use Componenta\Queue\Console\Internal\InputValues;
use Componenta\Queue\FailedMessageStoreInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'queue:failed:redrive', description: 'Explicitly redrive one failure with its original identity and raw message')]
final class FailureRedriveCommand extends Command
{
    /** @param \Closure(string):FailedMessageStoreInterface $failures */
    public function __construct(private readonly \Closure $failures)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('queue', InputArgument::REQUIRED, 'Configured queue name')
            ->addArgument('failure-id', InputArgument::REQUIRED, 'Stable failure record ID')
            ->addOption('delay-ms', null, InputOption::VALUE_REQUIRED, 'Non-negative redrive delay in milliseconds', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return CommandOutput::execute($output, function () use ($input): array {
            $queue = InputValues::text($input->getArgument('queue'));
            $id = InputValues::token($input->getArgument('failure-id'));
            $delay = InputValues::integer($input->getOption('delay-ms'));
            ($this->failures)($queue)->redrive($id, $delay);
            return ['failureId' => $id, 'status' => 'redriven', 'delayMilliseconds' => $delay];
        });
    }
}
