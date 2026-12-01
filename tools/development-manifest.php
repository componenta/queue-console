<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$core = realpath($argv[1] ?? $root . '/../componenta-queue');
if ($core === false || !is_file($core . '/composer.json')) {
    throw new RuntimeException('Pass the path to a reviewed componenta/queue checkout.');
}
$dependency = json_decode(file_get_contents($core . '/composer.json'), true, 32, JSON_THROW_ON_ERROR);
if ($dependency['name'] !== 'componenta/queue') {
    throw new RuntimeException('The development path must contain componenta/queue.');
}
$manifest = json_decode(file_get_contents($root . '/composer.json'), true, 32, JSON_THROW_ON_ERROR);
$manifest['require']['componenta/queue'] = '^1.0@dev';
$manifest['require']['componenta/clock'] = 'dev-refactor/monotonic-standalone-clock-2026-11-29#155f2d68490f7c3c276502dfcebd7a6642541903 as 2.0.x-dev';
if (isset($dependency['require']['componenta/backoff'])) {
    $manifest['require']['componenta/backoff'] = 'dev-main#45a4a9804fcc399e95cdacc97d1800214fb4a573 as 1.0.x-dev';
}
if (isset($argv[2])) {
    if (!in_array($argv[2], ['^7.4', '^8.0'], true)) {
        throw new RuntimeException('The optional Symfony test constraint must be ^7.4 or ^8.0.');
    }
    $manifest['require']['symfony/console'] = $argv[2];
}
$manifest['repositories'] = [[
    'type' => 'path', 'url' => $core,
    'options' => ['symlink' => true, 'versions' => ['componenta/queue' => '1.0.x-dev']],
]];
$manifest['repositories'][] = ['type' => 'git', 'url' => 'https://github.com/componenta/clock.git', 'only' => ['componenta/clock']];
if (isset($manifest['require']['componenta/backoff'])) {
    $manifest['repositories'][] = ['type' => 'git', 'url' => 'https://github.com/componenta/backoff.git', 'only' => ['componenta/backoff']];
}
file_put_contents($root . '/composer.dev.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
fwrite(STDOUT, "Generated composer.dev.json with an explicit unreleased core dependency.\n");
