#!/usr/bin/env php
<?php

declare(strict_types=1);

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

const MANUAL_PACKAGE = 'sanchous98/pest-plugin-formal';
const MANUAL_VERSION = '1.0.0';

$root = dirname(__DIR__, 2);
$workDirectory = $root . '/build/manual-validation';
$channels = ['path', 'dist'];

foreach ($argv as $argument) {
    if (str_starts_with($argument, '--work-dir=')) {
        $workDirectory = substr($argument, strlen('--work-dir='));
    }

    if (str_starts_with($argument, '--channel=')) {
        $channel = substr($argument, strlen('--channel='));

        if (! in_array($channel, ['path', 'dist', 'both'], true)) {
            fwrite(STDERR, "Manual validation failed: --channel must be path, dist or both.\n");
            exit(1);
        }

        $channels = $channel === 'both' ? ['path', 'dist'] : [$channel];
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

function copyExampleTree(string $source, string $destination): void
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

        $target = $destination . '/' . $relative;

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
function composerExecutable(string $path): array
{
    return str_ends_with(strtolower($path), '.phar') ? [PHP_BINARY, $path] : [$path];
}

/**
 * @return list<string>
 */
function composerCommand(): array
{
    $configured = getenv('FORMAL_COMPOSER');

    if (is_string($configured) && trim($configured) !== '') {
        return composerExecutable($configured);
    }

    $composerBinary = getenv('COMPOSER_BINARY');

    if (is_string($composerBinary) && trim($composerBinary) !== '') {
        return composerExecutable($composerBinary);
    }

    foreach (['composer', 'composer.phar'] as $candidate) {
        $found = new ExecutableFinder()->find($candidate);

        if ($found !== null) {
            return composerExecutable($found);
        }
    }

    manualFail('Composer executable was not found. Set FORMAL_COMPOSER=/path/to/composer (or composer.phar), run via a Composer script so COMPOSER_BINARY is available, or add composer/composer.phar to PATH.');
}

/**
 * @param  list<string>  $command
 * @param  array<string, string|false>|null  $environment
 */
function runCommand(array $command, string $cwd, int $timeout = 300, ?array $environment = null): Process
{
    $process = new Process($command, $cwd, $environment, null, $timeout);
    $process->run();

    return $process;
}

/**
 * @param  list<string>  $command
 * @param  array<string, string|false>|null  $environment
 */
function requireSuccess(array $command, string $cwd, int $timeout = 300, ?array $environment = null): string
{
    $process = runCommand($command, $cwd, $timeout, $environment);
    $output = $process->getOutput() . $process->getErrorOutput();

    if ($process->getExitCode() !== 0) {
        manualFail('Command failed: ' . implode(' ', $command) . "\n" . $output);
    }

    return $output;
}

/**
 * @param  list<array<string, mixed>>  $repositories
 */
function writeProjectComposerJson(string $project, string $name, array $repositories): void
{
    if (! is_dir($project) && ! mkdir($project, 0o777, true) && ! is_dir($project)) {
        manualFail("Unable to create project directory: {$project}");
    }

    file_put_contents(
        $project . '/composer.json',
        json_encode([
            'name' => 'pest-formal/manual-fixture-' . $name,
            'description' => 'Clean 1.0 manual fixture installation',
            'type' => 'project',
            'license' => 'MIT',
            'require' => [
                'php' => '^8.4',
                'pestphp/pest' => '~5.4.0',
                MANUAL_PACKAGE => MANUAL_VERSION,
            ],
            'repositories' => $repositories,
            'minimum-stability' => 'stable',
            'prefer-stable' => true,
            'config' => [
                'sort-packages' => true,
                'preferred-install' => 'dist',
                'allow-plugins' => ['pestphp/pest-plugin' => true],
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
    );
}

function validateProject(string $root, string $project, string $label): void
{
    copyExampleTree($root . '/examples/manual', $project);

    $install = runCommand([
        ...composerCommand(),
        'install',
        '--no-interaction',
        '--no-progress',
        '--prefer-dist',
    ], $project, 300);

    if ($install->getExitCode() !== 0) {
        manualFail("Composer install failed for {$label}:\n" . $install->getOutput() . $install->getErrorOutput());
    }

    $installed = json_decode((string) file_get_contents($project . '/vendor/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
    $installedPackages = is_array($installed['packages'] ?? null) ? $installed['packages'] : $installed;
    $installedVersion = null;

    foreach ($installedPackages as $entry) {
        if (is_array($entry) && ($entry['name'] ?? null) === MANUAL_PACKAGE) {
            $installedVersion = $entry['version'] ?? null;
        }
    }

    if ($installedVersion !== MANUAL_VERSION) {
        manualFail("Unexpected installed package version for {$label}: " . var_export($installedVersion, true));
    }

    $plugins = json_decode((string) file_get_contents($project . '/vendor/pest-plugins.json'), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($plugins) || ! in_array(\Pest\Formal\Plugin::class, $plugins, true)) {
        manualFail("Pest Formal plugin was not registered by Composer ({$label}).");
    }

    $pestOutput = requireSuccess([
        PHP_BINARY,
        $project . '/vendor/bin/pest',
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
            manualFail("Pest output is missing for {$label}: {$expected}\n{$pestOutput}");
        }
    }

    $replayOutput = requireSuccess([
        PHP_BINARY,
        $project . '/vendor/bin/pest-formal',
        'replay',
        '--spec=' . $project . '/counterexample/property.php',
        '--witness=' . $project . '/counterexample/witness.json',
        '--php=' . $project . '/counterexample/predicate.php',
        '--budget=200',
    ], $project, 120);

    foreach (['Status: refuted', 'Model replay:', 'PHP predicate: false', 'Replay classification: model_violation'] as $expected) {
        if (! str_contains($replayOutput, $expected)) {
            manualFail("Replay output is missing for {$label}: {$expected}\n{$replayOutput}");
        }
    }

    echo "1.0 manual clean fixture validated for " . MANUAL_VERSION . " ({$label}): installation, first proof, counterexample replay and conformance passed.\n";
}

try {
    $package = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    if (($package['name'] ?? null) !== MANUAL_PACKAGE) {
        manualFail('composer.json package name is invalid.');
    }

    if (($package['license'] ?? null) !== 'MIT') {
        manualFail('composer.json license is not MIT.');
    }

    $expectedRepository = 'https://github.com/andreapalladiokiv/pest-plugin-formal';

    if (($package['homepage'] ?? null) !== $expectedRepository) {
        manualFail('composer.json homepage does not point to the canonical repository.');
    }

    foreach ([
        'issues' => $expectedRepository . '/issues',
        'source' => $expectedRepository,
        'docs' => $expectedRepository . '/tree/main/docs',
    ] as $supportKey => $supportUrl) {
        if (($package['support'][$supportKey] ?? null) !== $supportUrl) {
            manualFail("composer.json support.{$supportKey} does not point to the canonical repository.");
        }
    }

    if (! is_file($root . '/examples/manual/tests/ManualTest.php')) {
        manualFail('The shipped examples/manual project is missing.');
    }

    removeTree($workDirectory);
    mkdir($workDirectory, 0o777, true);

    if (in_array('path', $channels, true)) {
        $project = $workDirectory . '/project';
        writeProjectComposerJson($project, 'path', [[
            'type' => 'path',
            'url' => $root,
            'options' => [
                'symlink' => true,
                'versions' => [MANUAL_PACKAGE => MANUAL_VERSION],
            ],
        ]]);
        validateProject($root, $project, 'path repository');
    }

    if (in_array('dist', $channels, true)) {
        $artifactDirectory = $workDirectory . '/dist/artifacts';
        mkdir($artifactDirectory, 0o777, true);
        $baseName = 'sanchous98-pest-plugin-formal-' . MANUAL_VERSION;
        $archive = $artifactDirectory . '/' . $baseName . '.zip';
        requireSuccess([
            ...composerCommand(),
            'archive',
            '--format=zip',
            '--dir=' . $artifactDirectory,
            '--file=' . $baseName,
        ], $root, 180, ['COMPOSER_ROOT_VERSION' => MANUAL_VERSION]);

        if (! is_file($archive)) {
            manualFail('Composer archive did not create the manual validation archive.');
        }

        $project = $workDirectory . '/dist/project';
        $distPackage = $package;
        unset($distPackage['repositories'], $distPackage['archive']);
        $distPackage['version'] = MANUAL_VERSION;
        $encodedArchivePath = implode('/', array_map('rawurlencode', explode('/', (string) realpath($archive))));
        $distPackage['dist'] = [
            'type' => 'zip',
            'url' => 'file://' . $encodedArchivePath,
        ];
        writeProjectComposerJson($project, 'dist', [[
            'type' => 'package',
            'package' => $distPackage,
        ]]);
        validateProject($root, $project, 'dist archive');
    }

    exit(0);
} catch (Throwable $exception) {
    manualFail($exception->getMessage());
}
