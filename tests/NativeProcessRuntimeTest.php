<?php

declare(strict_types=1);

use Componenta\Clock\ManualMonotonicClock;
use Componenta\Clock\ManualSleeper;
use Componenta\Clock\MonotonicClockInterface;
use Componenta\Queue\Console\NativeProcessRuntime;

it('reads exact shared nanoseconds without changing units or retaining stale time', function (): void {
    $source = new ManualMonotonicClock(17);
    $runtime = new NativeProcessRuntime($source);

    expect($runtime->nanoseconds())->toBe(17);
    $source->advance(1_000_000);
    expect($runtime->nanoseconds())->toBe(1_000_017);
});

it('rejects approximate readings for the 64-bit process runtime', function (): void {
    $source = new class () implements MonotonicClockInterface {
        public function nowNanoseconds(): float
        {
            return 17.0;
        }
    };

    expect(fn () => (new NativeProcessRuntime($source))->nanoseconds())
        ->toThrow(RuntimeException::class);
});

it('uses the shared sleeper without changing the positive-microsecond contract', function (): void {
    $clock = new ManualMonotonicClock(123);
    $runtime = new NativeProcessRuntime($clock, new ManualSleeper($clock));

    $runtime->sleep(1);
    expect($runtime->nanoseconds())->toBe(1_123);
    $runtime->sleep(16);
    expect($runtime->nanoseconds())->toBe(17_123);

    foreach ([0, -1] as $invalid) {
        expect(fn () => $runtime->sleep($invalid))->toThrow(InvalidArgumentException::class);
        expect($runtime->nanoseconds())->toBe(17_123);
    }
});
