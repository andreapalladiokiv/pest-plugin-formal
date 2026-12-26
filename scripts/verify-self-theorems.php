#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Independent checker for the reviewed self-verification theorem manifest.
 *
 * This script deliberately does not load Composer autoloading, Pest Formal
 * classes, the plugin's Lean runner/verifier or any proof cache. It reads the
 * reviewed manifest, builds the Lean module from source with the pinned
 * toolchain, generates an independent Lean inspection command, and asks Lean
 * directly for theorem kind, exact type and transitive axioms.
 */

const MANIFEST_SCHEMA = 'pest-formal-self-verification-manifest';
const MANIFEST_VERSION = 1;

/**
 * @param  list<string>  $arguments
 */
function selfTheoremUsage(array $arguments): never
{
    $program = $arguments[0] ?? 'scripts/verify-self-theorems.php';
    fwrite(STDERR, "Usage:\n");
    fwrite(STDERR, "  {$program} [--manifest=<path>] [--project=<path>] [--module=<name>] [--timeout=<seconds>] [--no-build] [--help]\n");
    exit(2);
}

function selfTheoremFindExecutable(string $name): ?string
{
    $path = getenv('PATH');

    if (! is_string($path) || $path === '') {
        return null;
    }

    foreach (explode(PATH_SEPARATOR, $path) as $directory) {
        if ($directory === '' || $directory[0] !== '/') {
            continue;
        }

        $candidate = rtrim($directory, '/') . '/' . $name;
        $real = realpath($candidate);

        if ($real !== false && is_file($real) && is_executable($real)) {
            return $real;
        }
    }

    return null;
}

/**
 * @param  list<string>  $command
 * @param  array<string, string>  $environment
 * @return array{exitCode: ?int, timedOut: bool, stdout: string, stderr: string}
 */
function selfTheoremRunCommand(array $command, string $workingDirectory, array $environment = [], float $timeoutSeconds = 300.0): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $setsid = PHP_OS_FAMILY === 'Windows' ? null : selfTheoremFindExecutable('setsid');
    $processCommand = $setsid === null ? $command : [$setsid, ...$command];
    $processEnvironment = $environment === [] ? null : array_merge(getenv(), $environment);
    $process = proc_open($processCommand, $descriptors, $pipes, $workingDirectory, $processEnvironment);

    if (! is_resource($process)) {
        throw new RuntimeException('Unable to start command: ' . implode(' ', $command));
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + max(0.001, $timeoutSeconds);
    $timedOut = false;
    $exitCode = 0;

    while (true) {
        $status = proc_get_status($process);
        $read = [$pipes[1], $pipes[2]];
        $write = null;
        $except = null;

        if (@stream_select($read, $write, $except, 0, 100_000) > 0) {
            foreach ($read as $stream) {
                $chunk = stream_get_contents($stream);

                if ($stream === $pipes[1]) {
                    $stdout .= (string) $chunk;
                } else {
                    $stderr .= (string) $chunk;
                }
            }
        }

        if (! $status['running']) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            $exitCode = $status['exitcode'];
            break;
        }

        if (microtime(true) >= $deadline) {
            $timedOut = true;
            $pid = $status['pid'];

            if ($pid > 0 && function_exists('posix_kill')) {
                @posix_kill(-$pid, 9);
                @posix_kill($pid, 9);
            }

            @proc_terminate($process, 9);
            $drainDeadline = microtime(true) + 0.5;

            while (microtime(true) < $drainDeadline) {
                $read = [$pipes[1], $pipes[2]];
                $write = null;
                $except = null;

                if (@stream_select($read, $write, $except, 0, 20_000) > 0) {
                    foreach ($read as $stream) {
                        $chunk = stream_get_contents($stream);

                        if ($stream === $pipes[1]) {
                            $stdout .= (string) $chunk;
                        } else {
                            $stderr .= (string) $chunk;
                        }
                    }
                }

                $status = proc_get_status($process);

                if (! $status['running']) {
                    break;
                }
            }

            break;
        }
    }

    fclose($pipes[1]);
    fclose($pipes[2]);
    $closedExitCode = proc_close($process);

    if (! $timedOut && $exitCode === -1) {
        $exitCode = $closedExitCode;
    }

    return [
        'exitCode' => $timedOut ? null : $exitCode,
        'timedOut' => $timedOut,
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

/**
 * @return array{
 *     module: string,
 *     allowedAxioms: list<string>,
 *     theorems: list<array{name: string, type: string, required: bool}>
 * }
 */
function selfTheoremLoadManifest(string $path): array
{
    if (! is_file($path)) {
        fwrite(STDERR, "Self-verification manifest not found: {$path}\n");
        exit(2);
    }

    try {
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        fwrite(STDERR, "Invalid self-verification manifest JSON: {$exception->getMessage()}\n");
        exit(2);
    }

    if (! is_array($decoded)
        || ($decoded['schema'] ?? null) !== MANIFEST_SCHEMA
        || ($decoded['version'] ?? null) !== MANIFEST_VERSION) {
        fwrite(STDERR, "Unsupported self-verification manifest schema or version.\n");
        exit(2);
    }

    $module = $decoded['module'] ?? null;

    if (! is_string($module) || preg_match('/^[A-Za-z_][A-Za-z0-9_\']*(?:\.[A-Za-z_][A-Za-z0-9_\']*)*$/', $module) !== 1) {
        fwrite(STDERR, "Self-verification manifest module is missing or invalid.\n");
        exit(2);
    }

    $allowed = $decoded['allowedAxioms'] ?? null;

    if (! is_array($allowed) || $allowed === [] || ! array_is_list($allowed)) {
        fwrite(STDERR, "Self-verification manifest must list allowed axioms.\n");
        exit(2);
    }

    $allowedAxioms = [];

    foreach ($allowed as $axiom) {
        if (! is_string($axiom) || $axiom === '') {
            fwrite(STDERR, "Self-verification allowed axioms must be non-empty strings.\n");
            exit(2);
        }

        $allowedAxioms[] = $axiom;
    }

    $entries = $decoded['requiredTheorems'] ?? null;

    if (! is_array($entries) || $entries === [] || ! array_is_list($entries)) {
        fwrite(STDERR, "Self-verification manifest must list required theorems.\n");
        exit(2);
    }

    $theorems = [];
    $seen = [];
    $requiredCount = 0;

    foreach ($entries as $index => $entry) {
        if (! is_array($entry)
            || ! isset($entry['name'], $entry['type'])
            || ! is_string($entry['name']) || ! is_string($entry['type'])
            || trim($entry['name']) === '' || trim($entry['type']) === '') {
            fwrite(STDERR, "Malformed self-verification theorem entry at index {$index}.\n");
            exit(2);
        }

        if (isset($seen[$entry['name']])) {
            fwrite(STDERR, "Duplicate self-verification theorem entry: {$entry['name']}\n");
            exit(2);
        }

        $seen[$entry['name']] = true;
        $required = array_key_exists('required', $entry) ? $entry['required'] : true;

        if (! is_bool($required)) {
            fwrite(STDERR, "Self-verification theorem entry required must be Boolean: {$entry['name']}\n");
            exit(2);
        }

        if ($required) {
            $requiredCount++;
        }

        $theorems[] = ['name' => $entry['name'], 'type' => $entry['type'], 'required' => $required];
    }

    if ($requiredCount === 0) {
        fwrite(STDERR, "Self-verification manifest must have at least one required theorem.\n");
        exit(2);
    }

    return ['module' => $module, 'allowedAxioms' => $allowedAxioms, 'theorems' => $theorems];
}

/**
 * @param  list<string>  $values
 */
function selfTheoremLeanStringList(array $values, string $indent = '  '): string
{
    $lines = [];

    foreach ($values as $value) {
        $lines[] = $indent . json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    return implode(",\n", $lines);
}

/**
 * @param  list<array{name: string, type: string, required: bool}>  $theorems
 */
function selfTheoremLeanTheoremList(array $theorems): string
{
    $lines = [];

    foreach ($theorems as $theorem) {
        $lines[] = '  ('
            . json_encode($theorem['name'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . ', '
            . json_encode($theorem['type'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . ', '
            . ($theorem['required'] ? 'true' : 'false')
            . ')';
    }

    return implode(",\n", $lines);
}

/**
 * @param  list<string>  $arguments
 * @return array{manifest: string, project: string, module: string|null, build: bool, timeout: float}
 */
function selfTheoremParseArguments(array $arguments): array
{
    $options = [
        'manifest' => dirname(__DIR__) . '/lean/self-verification-manifest.json',
        'project' => dirname(__DIR__),
        'module' => null,
        'build' => true,
        'timeout' => 300.0,
    ];
    $count = count($arguments);

    for ($index = 1; $index < $count; $index++) {
        $argument = $arguments[$index];

        if ($argument === '--help' || $argument === '-h') {
            selfTheoremUsage($arguments);
        }

        if ($argument === '--no-build') {
            $options['build'] = false;
            continue;
        }

        if (str_starts_with($argument, '--manifest=')) {
            $options['manifest'] = substr($argument, strlen('--manifest='));
            continue;
        }

        if (str_starts_with($argument, '--project=')) {
            $options['project'] = substr($argument, strlen('--project='));
            continue;
        }

        if (str_starts_with($argument, '--module=')) {
            $options['module'] = substr($argument, strlen('--module='));
            continue;
        }

        if (str_starts_with($argument, '--timeout=')) {
            $value = substr($argument, strlen('--timeout='));

            if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value <= 0) {
                fwrite(STDERR, "Self-verification timeout must be a positive number of seconds.\n");
                exit(2);
            }

            $options['timeout'] = (float) $value;
            continue;
        }

        fwrite(STDERR, "Unknown argument: {$argument}\n");
        selfTheoremUsage($arguments);
    }

    if (! is_dir($options['project'])) {
        fwrite(STDERR, "Lean project directory not found: {$options['project']}\n");
        exit(2);
    }

    if (is_string($options['module']) && preg_match('/^[A-Za-z_][A-Za-z0-9_\']*(?:\.[A-Za-z_][A-Za-z0-9_\']*)*$/', $options['module']) !== 1) {
        fwrite(STDERR, "Invalid Lean module name: {$options['module']}\n");
        exit(2);
    }

    return $options;
}

$options = selfTheoremParseArguments($argv);
$manifestPath = realpath($options['manifest']);

if ($manifestPath === false) {
    fwrite(STDERR, "Self-verification manifest not found: {$options['manifest']}\n");
    exit(2);
}

$projectDirectory = realpath($options['project']);

if ($projectDirectory === false) {
    fwrite(STDERR, "Lean project directory not found: {$options['project']}\n");
    exit(2);
}

$manifest = selfTheoremLoadManifest($manifestPath);
$module = $options['module'] ?? $manifest['module'];

if ($options['build']) {
    $build = selfTheoremRunCommand(['lake', 'build', $module], $projectDirectory, [], $options['timeout']);

    if ($build['timedOut']) {
        fwrite(STDERR, "Lean build timed out after {$options['timeout']} seconds.\n");
        exit(1);
    }

    if ($build['exitCode'] !== 0) {
        fwrite(STDERR, "Lean build failed for module {$module} in {$projectDirectory}.\n");
        fwrite(STDERR, $build['stdout'] . $build['stderr']);

        exit(1);
    }
}

$inspectorTemplate = (string) file_get_contents(__DIR__ . '/self-theorem-inspector.lean');
$checkerRoot = $projectDirectory . '/build/self-verification';
$runId = getmypid() . '-' . bin2hex(random_bytes(8));
$runDirectory = $checkerRoot . '/run-' . $runId;

if (! @mkdir($runDirectory, 0o777, true) && ! is_dir($runDirectory)) {
    fwrite(STDERR, "Unable to create self-verification checker directory: {$runDirectory}\n");
    exit(2);
}

$checkerPath = $runDirectory . '/CheckSelfTheorems.lean';
$checkerSource = "import {$module}\n"
    . "import Lean\n\n"
    . "def expectedTheorems : List (String × String × Bool) := [\n"
    . selfTheoremLeanTheoremList($manifest['theorems']) . "\n"
    . "]\n\n"
    . "def allowedAxioms : List String := [\n"
    . selfTheoremLeanStringList($manifest['allowedAxioms']) . "\n"
    . "]\n\n"
    . $inspectorTemplate;
$check = null;
$writeFailed = false;

try {
    if (file_put_contents($checkerPath, $checkerSource) === false) {
        $writeFailed = true;
    } else {
        $check = selfTheoremRunCommand(['lake', 'env', 'lean', $checkerPath], $projectDirectory, [], $options['timeout']);
    }
} finally {
    @unlink($checkerPath);
    @rmdir($runDirectory);
    @rmdir($checkerRoot);
}

if ($writeFailed) {
    fwrite(STDERR, "Unable to write independent Lean checker: {$checkerPath}\n");
    exit(2);
}

$output = $check['stdout'] . $check['stderr'];
echo $output;

if ($check['timedOut']) {
    fwrite(STDERR, "Independent self-verification theorem check timed out after {$options['timeout']} seconds.\n");
    exit(1);
}

if ($check['exitCode'] !== 0) {
    fwrite(STDERR, "Independent self-verification theorem check failed.\n");
    exit(1);
}

exit(0);
