<?php

declare(strict_types=1);

namespace Componenta\Queue\Console;

enum StopReason: string
{
    case Requested = 'requested';
    case MessageLimit = 'message_limit';
    case RuntimeLimit = 'runtime_limit';
    case MemoryLimit = 'memory_limit';
    case EmptyPoll = 'empty_poll';
}
