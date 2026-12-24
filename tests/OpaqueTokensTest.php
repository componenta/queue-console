<?php

declare(strict_types=1);

use Componenta\Queue\Console\Command\FailureDiscardCommand;
use Componenta\Queue\Console\Command\FailureListCommand;
use Componenta\Queue\Console\Command\FailureRedriveCommand;
use Componenta\Queue\Console\Command\FailureShowCommand;
use Componenta\Queue\Console\Tests\Support\TokenStore;
use Symfony\Component\Console\Tester\CommandTester;

it('reuses an opaque cursor from JSON without rejecting or changing its control characters', function (): void {
    $store = new TokenStore();
    $list = new CommandTester(new FailureListCommand(fn () => $store));
    expect($list->execute(['queue' => 'orders']))->toBe(0);
    $output = $list->getDisplay();
    $page = json_decode($output, true, 16, JSON_THROW_ON_ERROR);

    expect($page['nextCursor'])->toBe(TokenStore::CURSOR)
        ->and($output)->not->toContain(TokenStore::CURSOR)
        ->and($list->execute(['queue' => 'orders', '--cursor' => $page['nextCursor']]))->toBe(0)
        ->and($store->calls)->toBe([['page', null], ['page', TokenStore::CURSOR]])
        ->and(json_decode($list->getDisplay(), true, 16, JSON_THROW_ON_ERROR))->toBe(['items' => [], 'nextCursor' => null]);
});

it('uses an opaque failure ID from JSON for the exact requested administrative operation', function (string $commandClass, string $operation): void {
    $store = new TokenStore();
    $list = new CommandTester(new FailureListCommand(fn () => $store));
    expect($list->execute(['queue' => 'orders']))->toBe(0);
    $page = json_decode($list->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
    $command = new CommandTester(new $commandClass(fn () => $store));

    expect($command->execute(['queue' => 'orders', 'failure-id' => $page['items'][0]['failureId']], ['decorated' => true]))->toBe(0)
        ->and($store->calls)->toBe([['page', null], [$operation, TokenStore::FAILURE_ID]]);
    $output = $command->getDisplay();
    $result = json_decode($output, true, 16, JSON_THROW_ON_ERROR);
    expect($result['failureId'] ?? $result['summary']['failureId'])->toBe(TokenStore::FAILURE_ID)
        ->and($output)->not->toContain(TokenStore::FAILURE_ID, 'private body');
})->with([
    [FailureShowCommand::class, 'find'],
    [FailureRedriveCommand::class, 'redrive'],
    [FailureDiscardCommand::class, 'discard'],
]);

it('rejects empty or invalid UTF-8 opaque input before resolving a store', function (string $field, string $value): void {
    $opens = 0;
    $open = function () use (&$opens): never {
        ++$opens;
        throw new RuntimeException('Invalid input must not open a store.');
    };
    $command = new CommandTester($field === 'cursor' ? new FailureListCommand($open) : new FailureRedriveCommand($open));
    $input = ['queue' => 'orders', $field === 'cursor' ? '--cursor' : 'failure-id' => $value];

    expect($command->execute($input))->toBe(2)
        ->and($opens)->toBe(0)
        ->and(json_decode($command->getDisplay(), true, 16, JSON_THROW_ON_ERROR))->toBe(['error' => ['type' => InvalidArgumentException::class]]);
})->with([
    'empty cursor' => ['cursor', ''],
    'non-UTF-8 cursor' => ['cursor', "\xff"],
    'empty failure ID' => ['failure ID', ''],
    'non-UTF-8 failure ID' => ['failure ID', "\xff"],
]);

it('continues rejecting control characters in queue labels before administrative composition', function (): void {
    $opens = 0;
    $command = new CommandTester(new FailureRedriveCommand(function () use (&$opens): never {
        ++$opens;
        throw new RuntimeException('Invalid queue labels must not open a store.');
    }));

    expect($command->execute(['queue' => "orders\nother", 'failure-id' => TokenStore::FAILURE_ID]))->toBe(2)
        ->and($opens)->toBe(0);
});
