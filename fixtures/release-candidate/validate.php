<?php

declare(strict_types=1);

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

const RC_PACKAGE = 'sanchous98/pest-plugin-formal';
const RC_VERSION = '1.0.0';

$root = dirname(__DIR__, 2);
$package = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
$workDirectory = $root . '/build/release-candidate';

foreach ($argv as $argument) {
    if (str_starts_with($argument, '--work-dir=')) {
        $workDirectory = substr($argument, strlen('--work-dir='));
    }
}

function fail(string $message): never
{
    fwrite(STDERR, "RC validation failed: {$message}\n");
    exit(1);
}

function removeDirectory(string $directory): void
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

function copyFixture(string $source, string $destination): void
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
        $base = strtok($relative, DIRECTORY_SEPARATOR);

        if (in_array($base, ['vendor', '.lake', '.formal-cache', 'build', '.phpunit.cache'], true)
            || $relative === 'composer.lock'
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

    fail('Composer executable was not found. Set FORMAL_COMPOSER=/path/to/composer (or composer.phar), run via a Composer script so COMPOSER_BINARY is available, or add composer/composer.phar to PATH.');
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
 */
function requireSuccess(array $command, string $cwd, int $timeout = 300): string
{
    $process = runCommand($command, $cwd, $timeout);
    $output = $process->getOutput() . $process->getErrorOutput();

    if ($process->getExitCode() !== 0) {
        fail('Command failed: ' . implode(' ', $command) . "\n" . $output);
    }

    return $output;
}

function writeFreshComposerJson(string $project, string $root, string $name): void
{
    $configuration = [
        'name' => 'pest-formal/rc-' . $name,
        'description' => 'Release candidate ' . RC_VERSION . ' fresh consumer project',
        'type' => 'project',
        'license' => 'MIT',
        'require' => [
            'php' => '^8.4',
            'pestphp/pest' => '~5.4.0',
            RC_PACKAGE => RC_VERSION,
        ],
        'repositories' => [[
            'type' => 'path',
            'url' => $root,
            'options' => [
                'symlink' => true,
                'versions' => [RC_PACKAGE => RC_VERSION],
            ],
        ]],
        'minimum-stability' => 'RC',
        'prefer-stable' => true,
        'config' => [
            'sort-packages' => true,
            'preferred-install' => 'dist',
            'allow-plugins' => ['pestphp/pest-plugin' => true],
        ],
    ];

    file_put_contents(
        $project . '/composer.json',
        json_encode($configuration, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
    );
}

function installProject(string $project): void
{
    $install = runCommand([
        ...composerCommand(),
        'install',
        '--no-interaction',
        '--no-progress',
        '--prefer-dist',
    ], $project, 300);
    $output = $install->getOutput() . $install->getErrorOutput();

    if ($install->getExitCode() !== 0) {
        fail("Composer install failed in {$project}:\n{$output}");
    }

    $installed = json_decode((string) file_get_contents($project . '/vendor/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
    $packages = is_array($installed['packages'] ?? null) ? $installed['packages'] : $installed;
    $foundVersion = null;

    foreach ($packages as $package) {
        if (is_array($package) && ($package['name'] ?? null) === RC_PACKAGE) {
            $foundVersion = $package['version'] ?? null;
        }
    }

    if ($foundVersion !== RC_VERSION) {
        fail('Fresh project installed unexpected candidate version: ' . var_export($foundVersion, true));
    }
}

try {
    $package = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    if (($package['name'] ?? null) !== RC_PACKAGE) {
        fail('composer.json package name is not ' . RC_PACKAGE);
    }

    if (($package['license'] ?? null) !== 'MIT') {
        fail('composer.json license is not MIT');
    }

    $expectedRepository = 'https://github.com/andreapalladiokiv/pest-plugin-formal';

    if (($package['homepage'] ?? null) !== $expectedRepository) {
        fail('composer.json homepage does not point to the canonical repository');
    }

    foreach ([
        'issues' => $expectedRepository . '/issues',
        'source' => $expectedRepository,
        'docs' => $expectedRepository . '/tree/main/docs',
    ] as $supportKey => $supportUrl) {
        if (($package['support'][$supportKey] ?? null) !== $supportUrl) {
            fail("composer.json support.{$supportKey} does not point to the canonical repository");
        }
    }

    removeDirectory($workDirectory);
    mkdir($workDirectory, 0o777, true);

    $quickstart = $workDirectory . '/quickstart';
    copyFixture($root . '/fixtures/quickstart/green', $quickstart);
    writeFreshComposerJson($quickstart, $root, 'quickstart');
    installProject($quickstart);

    $pestOutput = requireSuccess([PHP_BINARY, $quickstart . '/vendor/bin/pest', '--colors=never'], $quickstart, 180);

    foreach (['Lean proof Demo.cap', 'Lean proof Demo.addZero', 'Lean proof an accepted refund preserves the captured amount limit', 'runs ordinary Pest tests alongside proof checks'] as $expected) {
        if (! str_contains($pestOutput, $expected)) {
            fail("Quickstart output is missing: {$expected}\n{$pestOutput}");
        }
    }

    $filteredOutput = requireSuccess([PHP_BINARY, $quickstart . '/vendor/bin/pest', '--colors=never', '--filter=Demo.cap'], $quickstart, 180);

    if (! str_contains($filteredOutput, 'Lean proof Demo.cap') || str_contains($filteredOutput, 'Lean proof Demo.addZero')) {
        fail("Quickstart filtered run selected the wrong tests.\n{$filteredOutput}");
    }

    removeDirectory($quickstart . '/.formal-cache');
    requireSuccess([PHP_BINARY, $quickstart . '/vendor/bin/pest', '--colors=never', '--parallel'], $quickstart, 180);

    $reportOutput = requireSuccess([
        PHP_BINARY,
        $quickstart . '/vendor/bin/pest-formal',
        'verify',
        '--manifest=checks.json',
        '--json',
    ], $quickstart, 180);
    $report = json_decode($reportOutput, true, 512, JSON_THROW_ON_ERROR);

    if (($report['schema'] ?? null) !== 'pest-formal-report'
        || ($report['version'] ?? null) !== 1
        || ($report['status'] ?? null) !== 'passed'
        || ($report['checks'][0]['evidenceKind'] ?? null) !== 'lean_proof') {
        fail("Quickstart CLI report did not match the documented v1 schema.\n{$reportOutput}");
    }

    $failing = $workDirectory . '/failing';
    copyFixture($root . '/fixtures/quickstart/red', $failing);
    writeFreshComposerJson($failing, $root, 'failing');
    installProject($failing);

    $red = runCommand([PHP_BINARY, $failing . '/vendor/bin/pest', '--colors=never'], $failing, 180);
    $redOutput = $red->getOutput() . $red->getErrorOutput();

    if ($red->getExitCode() === 0) {
        fail("Failing example unexpectedly passed.\n{$redOutput}");
    }

    foreach (['Theorem: Demo.unfinished', 'Disallowed axioms: sorryAx', 'Theorem: Broken.failed', 'Broken.lean:4:', 'Status: statement_mismatch'] as $expected) {
        if (! str_contains($redOutput, $expected)) {
            fail("Failing example output is missing: {$expected}\n{$redOutput}");
        }
    }

    echo "Release candidate " . RC_VERSION . " validated in fresh Composer projects.\n";
    echo "Quickstart: normal, filtered, parallel and CLI report passed.\n";
    echo "Failing example: non-zero exit with expected Lean diagnostics.\n";
    echo "Package metadata: canonical repository andreapalladiokiv/pest-plugin-formal (main); Composer vendor sanchous98/pest-plugin-formal.\n";
    echo "Tag/publication remain BLOCKED; issue #33 was closed prematurely and needs reopening.\n";
    exit(0);
} catch (Throwable $exception) {
    fail($exception->getMessage());
}
