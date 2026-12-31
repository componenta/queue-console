<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Internal;

use Componenta\Queue\Console\Exception\WorkerRunException;
use Componenta\Queue\Exception\ProcessingException;
use Componenta\Queue\Exception\TransportException;
use Componenta\Queue\FailureSummary;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function preg_match;

/** @internal Emits escaped JSON, never exception messages, traces or implicit payload. */
final class CommandOutput
{
    /** @param callable():array<string,mixed> $operation */
    public static function execute(OutputInterface $output, callable $operation): int
    {
        try {
            self::write($output, $operation());
            return Command::SUCCESS;
        } catch (\Throwable $error) {
            $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            self::write($errorOutput, ['error' => self::error($error)]);
            return $error instanceof \InvalidArgumentException ? Command::INVALID : Command::FAILURE;
        }
    }

    /** @return array<string,string|null> */
    public static function summary(FailureSummary $summary): array
    {
        return [
            'failureId' => $summary->failureId, 'source' => $summary->source, 'messageId' => $summary->messageId,
            'failedAt' => $summary->failedAt->format('Y-m-d\TH:i:s.uP'), 'reason' => $summary->reason->value, 'status' => $summary->status->value,
        ];
    }

    /** @param array<string,mixed> $data */
    private static function write(OutputInterface $output, array $data): void
    {
        $output->writeln(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
    }

    /** @return array<string,mixed> */
    private static function error(\Throwable $error, int $depth = 0): array
    {
        $type = get_debug_type($error);
        // PHP class names can contain arbitrary bytes; error reporting must remain encodable.
        $data = ['type' => preg_match('//u', $type) === 1 ? $type : \Throwable::class];
        if ($error instanceof TransportException) {
            $data['outcome'] = $error->outcome->value;
        }
        if ($depth >= 3) {
            return $data;
        }
        if ($error instanceof WorkerRunException) {
            $data['runError'] = self::error($error->runError, $depth + 1);
            $data['closeError'] = self::error($error->closeError, $depth + 1);
        } elseif ($error instanceof ProcessingException) {
            $data['infrastructureError'] = self::error($error->infrastructureError, $depth + 1);
            if ($error->processingError !== null) {
                $data['processingError'] = self::error($error->processingError, $depth + 1);
            }
            if ($error->closeError !== null) {
                $data['closeError'] = self::error($error->closeError, $depth + 1);
            }
        }
        return $data;
    }
}
