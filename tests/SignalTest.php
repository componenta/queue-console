<?php

declare(strict_types=1);

use Componenta\Queue\Console\Tests\Support\SignalProcess;

beforeEach(function (): void {
    if (!function_exists('pcntl_signal') || !function_exists('posix_kill')) {
        $this->markTestSkipped('Requires POSIX process signals.');
    }
});

it('drains a real handler after a real process signal before closing and never polls again', function (string $signal): void {
    $process = new SignalProcess('handler');
    expect($process->read())->toBe(['event' => 'opened', 'queue' => 'orders']);
    expect($process->read())->toBe(['event' => 'poll', 'wait' => 0]);
    expect($process->read())->toBe(['event' => 'handling', 'id' => 'first']);
    $process->signal(constant($signal));
    $process->command('check');
    expect($process->read())->toBe(['event' => 'still_in_flight']);
    $process->command('release');
    expect($process->read())->toBe(['event' => 'handler_returned']);
    expect($process->read())->toBe(['event' => 'acknowledged']);
    expect($process->read())->toBe(['event' => 'closed']);
    $report = $process->read();
    expect($report['processed'])->toBe(1)->and($report['stoppedBecause'])->toBe('requested');
    expect($process->read())->toBe(['event' => 'exit', 'code' => 0]);
    expect($process->finish())->toBe(0);
})->with(['SIGTERM', 'SIGINT']);

it('drains a delivery returned by an already running receive after a real stop signal', function (string $signal): void {
    $process = new SignalProcess('receive');
    expect($process->read())->toBe(['event' => 'opened', 'queue' => 'orders']);
    expect($process->read())->toBe(['event' => 'poll', 'wait' => 0]);
    expect($process->read())->toBe(['event' => 'receiving']);
    $process->signal(constant($signal));
    $process->command('check');
    expect($process->read())->toBe(['event' => 'still_in_flight']);
    $process->command('release');
    expect($process->read())->toBe(['event' => 'handling', 'id' => 'first']);
    expect($process->read())->toBe(['event' => 'handler_returned']);
    expect($process->read())->toBe(['event' => 'acknowledged']);
    expect($process->read())->toBe(['event' => 'closed']);
    $report = $process->read();
    expect($report['processed'])->toBe(1)->and($report['stoppedBecause'])->toBe('requested');
    expect($process->read())->toBe(['event' => 'exit', 'code' => 0]);
    expect($process->finish())->toBe(0);
})->with(['SIGTERM', 'SIGINT']);

it('interrupts idle waiting on a real stop signal without another receive', function (string $signal): void {
    $process = new SignalProcess('idle');
    expect($process->read())->toBe(['event' => 'opened', 'queue' => 'orders']);
    expect($process->read())->toBe(['event' => 'poll', 'wait' => 0]);
    expect($process->read())->toBe(['event' => 'idle']);
    $process->signal(constant($signal));
    expect($process->read())->toBe(['event' => 'closed']);
    $report = $process->read();
    expect($report['processed'])->toBe(0)->and($report['stoppedBecause'])->toBe('requested');
    expect($process->read())->toBe(['event' => 'exit', 'code' => 0]);
    expect($process->finish())->toBe(0);
})->with(['SIGTERM', 'SIGINT']);
