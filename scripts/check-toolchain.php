#!/usr/bin/env php
<?php

declare(strict_types=1);

const TESTED_PEST_SERIES = ['5.4', '5.5'];
const PACKAGE_PEST_CONSTRAINT = '^5.4';
const EXPECTED_LEAN_TOOLCHAIN = 'leanprover/lean4:v4.37.1';
const EXPECTED_LEAN_VERSION = '4.37.1';

$root = dirname(__DIR__);
$project = $root;
$skipLean = false;
$pestSeries = TESTED_PEST_SERIES[0];

foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--skip-lean') {
        $skipLean = true;

        continue;
    }

    if (str_starts_with($argument, '--project=')) {
        $project = substr($argument, strlen('--project='));

        if ($project === '') {
            fwrite(STDERR, "Toolchain check failed: --project path is empty.\n");
            exit(1);
        }

        continue;
    }

    if (str_starts_with($argument, '--pest=')) {
        $pestSeries = substr($argument, strlen('--pest='));

        if (! in_array($pestSeries, TESTED_PEST_SERIES, true)) {
            fwrite(STDERR, 'Toolchain check failed: --pest must be one of ' . implode(', ', TESTED_PEST_SERIES) . ".\n");
            exit(1);
        }

        continue;
    }

    if ($argument === '--help' || $argument === '-h') {
        echo "Usage: php scripts/check-toolchain.php [--project=<dir>] [--pest=<series>] [--skip-lean]\n";
        exit(0);
    }

    fwrite(STDERR, "Toolchain check failed: unknown argument {$argument}\n");
    exit(1);
}

if (! str_starts_with($project, '/')) {
    $project = getcwd() . '/' . $project;
}

$project = rtrim($project, '/');

function toolchainFail(string $message): never
{
    fwrite(STDERR, "Toolchain check failed: {$message}\n");
    exit(1);
}

/**
 * @param  list<string>  $command
 * @return array{exitCode: int, output: string}
 */
function runToolCommand(array $command): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes);

    if (! is_resource($process)) {
        return ['exitCode' => 127, 'output' => 'Unable to start ' . implode(' ', $command)];
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    return [
        'exitCode' => $exitCode,
        'output' => trim((string) $stdout . "\n" . (string) $stderr),
    ];
}

/**
 * Constraints that keep a fixture or an example on one tested Pest series.
 *
 * @return list<string>
 */
function projectPestConstraints(): array
{
    return array_map(static fn(string $series): string => "~{$series}.0", TESTED_PEST_SERIES);
}

$fixtureComposerFiles = glob($root . '/fixtures/*/composer.json');
$nestedFixtureComposerFiles = glob($root . '/fixtures/*/*/composer.json');
$exampleComposerFiles = glob($root . '/examples/*/composer.json');
$composerFiles = array_values(array_unique(array_filter(array_merge(
    [$root . '/composer.json'],
    $fixtureComposerFiles === false ? [] : $fixtureComposerFiles,
    $nestedFixtureComposerFiles === false ? [] : $nestedFixtureComposerFiles,
    $exampleComposerFiles === false ? [] : $exampleComposerFiles,
), 'is_file')));

if ($composerFiles === []) {
    toolchainFail('No composer.json files were found to validate.');
}

foreach ($composerFiles as $composerFile) {
    $composer = json_decode((string) file_get_contents($composerFile), true, 512, JSON_THROW_ON_ERROR);
    $constraint = $composer['require']['pestphp/pest'] ?? null;

    $allowed = $composerFile === $root . '/composer.json' ? [PACKAGE_PEST_CONSTRAINT] : projectPestConstraints();

    if (! is_string($constraint) || ! in_array($constraint, $allowed, true)) {
        toolchainFail(sprintf(
            '%s must require pestphp/pest %s; found %s.',
            $composerFile,
            implode(' or ', $allowed),
            var_export($constraint, true),
        ));
    }
}

$installedFile = $project . '/vendor/composer/installed.json';

if (! is_file($installedFile)) {
    toolchainFail("Installed package metadata not found: {$installedFile}. Run composer install first.");
}

$installed = json_decode((string) file_get_contents($installedFile), true, 512, JSON_THROW_ON_ERROR);
$packages = is_array($installed['packages'] ?? null) ? $installed['packages'] : $installed;
$pestVersion = null;

foreach ($packages as $package) {
    if (is_array($package) && ($package['name'] ?? null) === 'pestphp/pest') {
        $pestVersion = $package['version'] ?? null;
    }
}

if (! is_string($pestVersion)) {
    toolchainFail("pestphp/pest is not installed in {$project}.");
}

$normalizedPestVersion = ltrim($pestVersion, 'v');

if (preg_match('/^' . preg_quote($pestSeries, '/') . '\.\d+(?:\.\d+)?$/', $normalizedPestVersion) !== 1) {
    toolchainFail(sprintf(
        'Resolved pestphp/pest must be in tested %s.x series; found %s in %s.',
        $pestSeries,
        $pestVersion,
        $installedFile,
    ));
}

$toolchainFile = $root . '/lean-toolchain';

if (! is_file($toolchainFile)) {
    toolchainFail("Pinned Lean toolchain file not found: {$toolchainFile}");
}

$toolchain = trim((string) file_get_contents($toolchainFile));

if ($toolchain !== EXPECTED_LEAN_TOOLCHAIN) {
    toolchainFail(sprintf(
        'lean-toolchain must pin %s; found %s.',
        EXPECTED_LEAN_TOOLCHAIN,
        var_export($toolchain, true),
    ));
}

if (! $skipLean) {
    foreach (['lean', 'lake'] as $binary) {
        $result = runToolCommand([$binary, '--version']);

        if ($result['exitCode'] !== 0) {
            toolchainFail("{$binary} --version failed: {$result['output']}");
        }

        if (! str_contains($result['output'], EXPECTED_LEAN_VERSION)) {
            toolchainFail(sprintf(
                '%s must be Lean %s (pinned by lean-toolchain); got: %s',
                $binary,
                EXPECTED_LEAN_VERSION,
                $result['output'],
            ));
        }
    }
}

echo 'Resolved Pest: ' . $pestVersion . ' (tested ' . $pestSeries . ".x)\n";
echo 'Pinned Lean: ' . $toolchain . ($skipLean ? ' (version command skipped)' : ' (verified ' . EXPECTED_LEAN_VERSION . ')') . "\n";
echo "Toolchain compatibility check passed.\n";
