<?php

declare(strict_types=1);

namespace Componenta\Queue\Console;

/** A signal handler may only change this flag; it never settles or closes work. */
final class StopRequest
{
    private bool $requested = false;

    public function request(): void
    {
        $this->requested = true;
    }
    public function isRequested(): bool
    {
        return $this->requested;
    }
}
