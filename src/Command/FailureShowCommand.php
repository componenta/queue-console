<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Command;

use Componenta\Queue\Console\Internal\CommandOutput;
use Componenta\Queue\Console\Internal\InputValues;
use Componenta\Queue\Exception\FailureNotFoundException;
use Componenta\Queue\FailedMessageStoreInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function substr;

#[AsCommand(name: 'queue:failed:show', description: 'Inspect one failure; body and stored diagnostics require explicit options')]
final class FailureShowCommand extends Command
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
            ->addOption('include-body', null, InputOption::VALUE_NONE, 'Include a bounded base64 preview of the raw stored body')
            ->addOption('body-limit-bytes', null, InputOption::VALUE_REQUIRED, 'Body preview limit from 1 through 1048576 bytes', '65536')
            ->addOption('include-diagnostics', null, InputOption::VALUE_NONE, 'Include explicitly stored exception type and description');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return CommandOutput::execute($output, function () use ($input): array {
            $queue = InputValues::text($input->getArgument('queue'));
            $id = InputValues::token($input->getArgument('failure-id'));
            $bodyLimit = InputValues::integer($input->getOption('body-limit-bytes'), 1, 1_048_576);
            $includeBody = InputValues::flag($input->getOption('include-body'));
            $includeDiagnostics = InputValues::flag($input->getOption('include-diagnostics'));
            $failure = ($this->failures)($queue)->find($id) ?? throw new FailureNotFoundException('The requested failure does not exist.');
            $data = [
                'summary' => CommandOutput::summary($failure->summary),
                'delivery' => ['retryCount' => $failure->metadata->retryCount, 'deliveryCount' => $failure->metadata->deliveryCount,
                    'countAccuracy' => $failure->metadata->countAccuracy->value, 'receivedAt' => $failure->metadata->receivedAt->format('Y-m-d\TH:i:s.uP')],
                'rawBodyBytes' => strlen($failure->raw->body), 'rawHeaderCount' => count($failure->raw->headers->values),
            ];
            if ($includeBody) {
                $data['bodyBase64'] = base64_encode(substr($failure->raw->body, 0, $bodyLimit));
                $data['bodyTruncated'] = strlen($failure->raw->body) > $bodyLimit;
            }
            if ($includeDiagnostics) {
                $data['diagnostics'] = ['exceptionType' => $failure->details->exceptionType, 'description' => $failure->details->description];
            }
            return $data;
        });
    }
}
