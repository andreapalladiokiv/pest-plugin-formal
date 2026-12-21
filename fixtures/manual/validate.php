#!/usr/bin/env php
<?php

declare(strict_types=1);

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

const MANUAL_PACKAGE = 'sanchous98/pest-plugin-formal';

$root = dirname(__DIR__, 2);
$workDirectory = $root.'/build/manual-validation';

foreach ($argv as $argument) {
    if (str_starts_with($argument, '--work-dir=')) {
        $workDirectory = substr($argument, strlen('--work-dir='));
    }
}

function manualFail(string $message): never
{
    fwrite(STDERR, "Manual validation failed: {$message}\n");
    exit(1);
}

function removeTree(string $directory): void
{
    if (! is_dir($directory)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($directory);
}

function copyFixtureTree(string $source, string $destination): void
{
    if (! is_dir($destination) && ! mkdir($destination, 0o777, true) && ! is_dir($destination)) {
        throw new RuntimeException("Unable to create {$destination}");
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($items as $item) {
        $relative = substr($item->getPathname(), strlen($source) + 1);
        $top = strtok($relative, DIRECTORY_SEPARATOR);

        if (in_array($top, ['vendor', '.lake', '.formal-cache', 'build', '.phpunit.cache'], true)
            || $relative === 'composer.lock'
            || $relative === 'validate.php'
            || str_ends_with($relative, 'lake-manifest.json')
            || str_ends_with($relative, '.phpunit.result.cache')) {
            continue;
        }

        $target = $destination.'/'.$relative;

        if ($item->isDir()) {
            if (! is_dir($target)) {
                mkdir($target, 0o777, true);
            }
        } else {
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0o777, true);
            }

            copy($item->getPathname(), $target);
            chmod($target, $item->getPerms() & 0o777);
        }
    }
}

/**
 * @return list<string>
 */
function composerCommand(): array
{
    $configured = getenv('FORMAL_COMPOSER');

    if (is_string($configured) && $configured !== '') {
        return str_ends_with($configured, '.phar') ? [PHP_BINARY, $configured] : [$configured];
    }

    if (is_file('/home/dev/composer.phar')) {
        return [PHP_BINARY, '/home/dev/composer.phar'];
    }

    $composer = new ExecutableFinder()->find('composer');

    if ($composer === null) {
        manualFail('Composer executable was not found.');
    }

    return [$composer];
}

/**
 * @param  list<string>  $command
 */
function runCommand(array $command, string $cwd, int $timeout = 300): Process
{
    $process = new Process($command, $cwd, null, null, $timeout);
    $process->run();

    return $process;
}

/**
 * @param  list<string>  $command
 */
function requireSuccess(array $command, string $cwd, int $timeout = 300): string
{
    $process = runCommand($command, $cwd, $timeout);
    $output = $process->getOutput().$process->getErrorOutput();

    if ($process->getExitCode() !== 0) {
        manualFail('Command failed: '.implode(' ', $command)."\n".$output);
    }

    return $output;
}

try {
    $package = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $version = $package['version'] ?? null;

    if (($package['name'] ?? null) !== MANUAL_PACKAGE || ! is_string($version) || $version === '') {
        manualFail('composer.json package name/version is invalid.');
    }

    if (($package['license'] ?? null) !== 'MIT') {
        manualFail('composer.json license is not MIT.');
    }

    removeTree($workDirectory);
    mkdir($workDirectory, 0o777, true);
    $project = $workDirectory.'/project';
    copyFixtureTree(__DIR__, $project);

    $stability = str_contains($version, '-') ? 'dev' : 'stable';

    file_put_contents(
        $project.'/composer.json',
        json_encode([
            'name' => 'pest-formal/manual-fixture',
            'description' => 'Clean 1.0 manual fixture installation',
            'type' => 'project',
            'license' => 'MIT',
            'require' => [
                'php' => '^8.4',
                'pestphp/pest' => '^5.4',
                MANUAL_PACKAGE => $version,
            ],
            'repositories' => [[
                'type' => 'path',
                'url' => $root,
                'options' => ['symlink' => true],
            ]],
            'minimum-stability' => $stability,
            'prefer-stable' => true,
            'config' => [
                'sort-packages' => true,
                'preferred-install' => 'dist',
                'allow-plugins' => ['pestphp/pest-plugin' => true],
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
    );

    $install = runCommand([
        ...composerCommand(),
        'install',
        '--no-interaction',
        '--no-progress',
        '--prefer-dist',
    ], $project, 300);

    if ($install->getExitCode() !== 0) {
        manualFail("Composer install failed:\n".$install->getOutput().$install->getErrorOutput());
    }

    $installed = json_decode((string) file_get_contents($project.'/vendor/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
    $installedPackages = is_array($installed['packages'] ?? null) ? $installed['packages'] : $installed;
    $installedVersion = null;

    foreach ($installedPackages as $entry) {
        if (is_array($entry) && ($entry['name'] ?? null) === MANUAL_PACKAGE) {
            $installedVersion = $entry['version'] ?? null;
        }
    }

    if ($installedVersion !== $version) {
        manualFail('Unexpected installed package version: '.var_export($installedVersion, true));
    }

    $plugins = json_decode((string) file_get_contents($project.'/vendor/pest-plugins.json'), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($plugins) || ! in_array(\Pest\Formal\Plugin::class, $plugins, true)) {
        manualFail('Pest Formal plugin was not registered by Composer.');
    }

    $pestOutput = requireSuccess([
        PHP_BINARY,
        $project.'/vendor/bin/pest',
        '--colors=never',
    ], $project, 240);

    foreach ([
        'Lean proof Manual.cap',
        'Lean proof non-negative stays non-negative',
        'Counterexample manual off-by-one witness',
        'Conformance manual refund scenarios',
        'Conformance: 1/1 scenarios, 2/2 steps passed, 0 failures',
        'separate from Lean theorem proofs',
        'Status: refuted',
    ] as $expected) {
        if (! str_contains($pestOutput, $expected)) {
            manualFail("Pest output is missing: {$expected}\n{$pestOutput}");
        }
    }

    $replayOutput = requireSuccess([
        PHP_BINARY,
        $project.'/vendor/bin/pest-formal',
        'replay',
        '--spec='.$project.'/counterexample/property.php',
        '--witness='.$project.'/counterexample/witness.json',
        '--php='.$project.'/counterexample/predicate.php',
        '--budget=200',
    ], $project, 120);

    foreach (['Status: refuted', 'Model replay:', 'PHP predicate: false', 'Replay classification: model_violation'] as $expected) {
        if (! str_contains($replayOutput, $expected)) {
            manualFail("Replay output is missing: {$expected}\n{$replayOutput}");
        }
    }

    echo "1.0 manual clean fixture validated for {$version}: installation, first proof, counterexample replay and conformance passed.\n";
    exit(0);
} catch (Throwable $exception) {
    manualFail($exception->getMessage());
}
