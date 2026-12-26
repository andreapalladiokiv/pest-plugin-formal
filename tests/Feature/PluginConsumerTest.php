<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

it('installs the plugin from a path repository in a clean Pest 5 project', function (): void {
    $fixture = Tools::root() . '/fixtures/consumer';

    Tools::removeDirectory($fixture . '/vendor');
    Tools::removeDirectory($fixture . '/.lake');
    @unlink($fixture . '/composer.lock');

    $install = Tools::run([
        ...Tools::composerCommand(),
        'install',
        '--no-interaction',
        '--no-progress',
        '--prefer-dist',
    ], $fixture, 300);

    expect($install->getExitCode())->toBe(0, $install->getOutput() . $install->getErrorOutput());

    $pluginsFile = $fixture . '/vendor/pest-plugins.json';
    expect(file_exists($pluginsFile))->toBeTrue();

    /** @var list<string> $plugins */
    $plugins = json_decode((string) file_get_contents($pluginsFile), true, 512, JSON_THROW_ON_ERROR);
    expect($plugins)->toContain(\Pest\Formal\Plugin::class);

    $pest = Tools::run([
        PHP_BINARY,
        $fixture . '/vendor/bin/pest',
        '--colors=never',
    ], $fixture, 120);

    expect($pest->getExitCode())->toBe(0, $pest->getOutput() . $pest->getErrorOutput());
    expect($pest->getOutput())->toContain('loads the registered Pest Formal plugin');

    $filtered = Tools::run([
        PHP_BINARY,
        $fixture . '/vendor/bin/pest',
        '--colors=never',
        '--filter=documented Pest Formal functions',
    ], $fixture, 120);

    expect($filtered->getExitCode())->toBe(0, $filtered->getOutput() . $filtered->getErrorOutput());
    expect($filtered->getOutput())->toContain('exposes the documented Pest Formal functions');
    expect($filtered->getOutput())->not->toContain('loads the registered Pest Formal plugin');

    $parallel = Tools::run([
        PHP_BINARY,
        $fixture . '/vendor/bin/pest',
        '--colors=never',
        '--parallel',
    ], $fixture, 120);

    expect($parallel->getExitCode())->toBe(0, $parallel->getOutput() . $parallel->getErrorOutput());
});
