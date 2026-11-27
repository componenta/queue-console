<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Exception;

final class WorkerRunException extends \RuntimeException
{
    public function __construct(public readonly \Throwable $runError, public readonly \Throwable $closeError)
    {
        parent::__construct('Worker execution and final receiver cleanup both failed.', previous: $runError);
    }
}
