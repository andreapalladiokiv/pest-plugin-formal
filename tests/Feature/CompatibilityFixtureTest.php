<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

uses()->group('lean');

function installCleanFixture(string $fixture): void
{
    Tools::removeDirectory($fixture . '/vendor');
    Tools::removeDirectory($fixture . '/.formal-cache');
    Tools::removeDirectory($fixture . '/lean/.lake');
    Tools::removeDirectory($fixture . '/broken-lean/.lake');
    foreach (['/composer.lock', '/lean/lake-manifest.json', '/broken-lean/lake-manifest.json'] as $file) {
        if (is_file($fixture . $file)) {
            unlink($fixture . $file);
        }
    }

    $install = Tools::run([
        ...Tools::composerCommand(),
        'install',
        '--no-interaction',
        '--no-progress',
        '--prefer-dist',
    ], $fixture, 300);

    expect($install->getExitCode())->toBe(0, $install->getOutput() . $install->getErrorOutput());
}

it('runs clean quickstart consumer fixture normally, filtered, in parallel and through the JSON CLI', function (): void {
    $fixture = Tools::root() . '/fixtures/quickstart/green';
    installCleanFixture($fixture);

    expect(is_file($fixture . '/vendor/bin/pest-formal'))->toBeTrue();

    $normal = Tools::run([
        PHP_BINARY,
        $fixture . '/vendor/bin/pest',
        '--colors=never',
    ], $fixture, 180);
    $normalOutput = $normal->getOutput() . $normal->getErrorOutput();
    expect($normal->getExitCode())->toBe(0, $normalOutput);
    expect($normalOutput)->toContain('Lean proof Demo.cap');
    expect($normalOutput)->toContain('Lean proof Demo.addZero');
    expect($normalOutput)->toContain('Lean proof an accepted refund preserves the captured amount limit');
    expect($normalOutput)->toContain('runs ordinary Pest tests alongside proof checks');

    $filtered = Tools::run([
        PHP_BINARY,
        $fixture . '/vendor/bin/pest',
        '--colors=never',
        '--filter=Demo.cap',
    ], $fixture, 180);
    $filteredOutput = $filtered->getOutput() . $filtered->getErrorOutput();
    expect($filtered->getExitCode())->toBe(0, $filteredOutput);
    expect($filteredOutput)->toContain('Lean proof Demo.cap');
    expect($filteredOutput)->not->toContain('Lean proof Demo.addZero');

    Tools::removeDirectory($fixture . '/.formal-cache');
    $parallel = Tools::run([
        PHP_BINARY,
        $fixture . '/vendor/bin/pest',
        '--colors=never',
        '--parallel',
    ], $fixture, 180);
    $parallelOutput = $parallel->getOutput() . $parallel->getErrorOutput();
    expect($parallel->getExitCode())->toBe(0, $parallelOutput);

    $cli = Tools::run([
        PHP_BINARY,
        $fixture . '/vendor/bin/pest-formal',
        'verify',
        '--manifest=checks.json',
        '--json',
    ], $fixture, 180);
    $cliOutput = $cli->getOutput() . $cli->getErrorOutput();
    expect($cli->getExitCode())->toBe(0, $cliOutput);
    $report = json_decode($cli->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($report['schema'])->toBe('pest-formal-report');
    expect($report['version'])->toBe(1);
    expect($report['status'])->toBe('passed');
    expect($report['summary']['total'])->toBe(2);
    expect($report['summary']['passed'])->toBe(2);
    expect($report['checks'][0]['evidenceKind'])->toBe('lean_proof');
});
