<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Command;

use Componenta\Queue\Console\Internal\CommandOutput;
use Componenta\Queue\Console\Internal\InputValues;
use Componenta\Queue\FailedMessageStoreInterface;
use Componenta\Queue\FailureQuery;
use Componenta\Queue\FailureStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'queue:failed:list', description: 'Show one bounded page of failure summaries without message bodies')]
final class FailureListCommand extends Command
{
    /** @param \Closure(string):FailedMessageStoreInterface $failures */
    public function __construct(private readonly \Closure $failures)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('queue', InputArgument::REQUIRED, 'Configured queue name')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Page size from 1 through 500', '50')
            ->addOption('cursor', null, InputOption::VALUE_REQUIRED, 'Opaque cursor from the previous page')
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'pending, redriven or discarded; omitted selects all');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return CommandOutput::execute($output, function () use ($input): array {
            $queue = InputValues::text($input->getArgument('queue'));
            $limit = InputValues::integer($input->getOption('limit'), 1, 500);
            $cursor = $input->getOption('cursor');
            $cursor = $cursor === null ? null : InputValues::token($cursor);
            $status = $input->getOption('status');
            $status = $status === null ? null : (FailureStatus::tryFrom(InputValues::text($status)) ?? throw new \InvalidArgumentException('Unknown failure status.'));
            $page = ($this->failures)($queue)->page(new FailureQuery($limit, $cursor, $status));
            return ['items' => array_map(CommandOutput::summary(...), $page->items), 'nextCursor' => $page->nextCursor];
        });
    }
}
