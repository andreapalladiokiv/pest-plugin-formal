<?php

declare(strict_types=1);

use Pest\Formal\Tests\Support\Tools;

/**
 * @param  list<string>  $arguments
 */
uses()->group('lean');

function runFormalCli(array $arguments, int $timeout = 120): Symfony\Component\Process\Process
{
    return Tools::run([
        PHP_BINARY,
        Tools::root() . '/bin/pest-formal',
        ...$arguments,
    ], Tools::root(), $timeout);
}

function writeCheckManifest(string $path, array $checks): string
{
    file_put_contents($path, json_encode([
        'schema' => 'pest-formal-checks',
        'version' => 1,
        'checks' => $checks,
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

    return $path;
}

it('reports required and optional checks, warm cache hits, filtered runs and empty selection with documented exit codes', function (): void {
    $base = Tools::buildDirectory('verification-cli-required-optional');
    $project = $base . '/project';
    Tools::copyDirectory(Tools::root() . '/tests/Fixtures/lean-runner/verify', $project);
    $cache = $base . '/cache';
    $manifest = writeCheckManifest($base . '/checks.json', [
        [
            'id' => 'complete',
            'name' => 'Verification complete',
            'required' => true,
            'kind' => 'theorem',
            'project' => $project,
            'module' => 'VerificationCases',
            'declaration' => 'VerificationCases.complete',
            'expect' => '2 + 2 = 4',
            'timeout' => 120,
        ],
        [
            'id' => 'missing-declaration',
            'name' => 'Verification missing declaration',
            'required' => false,
            'kind' => 'theorem',
            'project' => $project,
            'module' => 'VerificationCases',
            'declaration' => 'VerificationCases.doesNotExist',
            'timeout' => 120,
        ],
    ]);
    $reportFile = $base . '/report.json';

    $process = runFormalCli([
        'verify',
        '--manifest=' . $manifest,
        '--cache-dir=' . $cache,
        '--json',
        '--output=' . $reportFile,
    ]);
    $output = $process->getOutput() . $process->getErrorOutput();
    expect($process->getExitCode())->toBe(0, $output);
    expect(is_file($reportFile))->toBeTrue();

    $decoded = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['schema'])->toBe('pest-formal-report');
    expect($decoded['version'])->toBe(1);
    expect($decoded['status'])->toBe('passed');
    expect($decoded['exitCode'])->toBe(0);
    expect($decoded['summary']['total'])->toBe(2);
    expect($decoded['summary']['passed'])->toBe(1);
    expect($decoded['summary']['failed'])->toBe(1);
    expect($decoded['summary']['requiredFailed'])->toBe(0);
    expect($decoded['summary']['optionalFailed'])->toBe(1);
    expect($decoded['checks'][0]['status'])->toBe('verified');
    expect($decoded['checks'][0]['passed'])->toBeTrue();
    expect($decoded['checks'][0]['evidenceKind'])->toBe('lean_proof');
    expect($decoded['checks'][0]['replay']['command'])->toContain('--manifest=')->toContain("--filter='complete'");
    expect($decoded['checks'][0]['details']['cacheKey'])->not->toBeNull();
    expect($decoded['checks'][1]['status'])->toBe('declaration_not_found');
    expect($decoded['checks'][1]['passed'])->toBeFalse();
    expect($decoded['checks'][1]['required'])->toBeFalse();
    expect($decoded['checks'][1]['replay']['command'])->toContain('missing-declaration');
    expect(json_decode((string) file_get_contents($reportFile), true, 512, JSON_THROW_ON_ERROR))->toBe($decoded);

    $warm = runFormalCli([
        'verify',
        '--manifest=' . $manifest,
        '--cache-dir=' . $cache,
        '--json',
    ]);
    $warmOutput = $warm->getOutput() . $warm->getErrorOutput();
    expect($warm->getExitCode())->toBe(0, $warmOutput);
    $warmDecoded = json_decode($warm->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($warmDecoded['checks'][0]['details']['cacheHit'])->toBeTrue();
    expect($warmDecoded['checks'][1]['details']['cacheHit'])->toBeTrue();

    $filtered = runFormalCli([
        'verify',
        '--manifest=' . $manifest,
        '--filter=complete',
        '--cache-dir=' . $cache,
    ]);
    $filteredOutput = $filtered->getOutput() . $filtered->getErrorOutput();
    expect($filtered->getExitCode())->toBe(0, $filteredOutput);
    expect($filteredOutput)->toContain('Report schema: pest-formal-report v1');
    expect($filteredOutput)->toContain('Status: passed');
    expect($filteredOutput)->toContain('Exit code: 0');
    expect($filteredOutput)->toContain('Summary: total=1 passed=1 failed=0 requiredFailed=0 optionalFailed=0');
    expect($filteredOutput)->toContain('PASS Verification complete (required, verified) [lean_proof]');
    expect($filteredOutput)->toContain('replay: ');

    $empty = runFormalCli([
        'verify',
        '--manifest=' . $manifest,
        '--filter=no-such-check',
        '--json',
    ]);
    $emptyOutput = $empty->getOutput() . $empty->getErrorOutput();
    expect($empty->getExitCode())->toBe(3, $emptyOutput);
    $emptyDecoded = json_decode($empty->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($emptyDecoded['status'])->toBe('empty');
    expect($emptyDecoded['exitCode'])->toBe(3);
    expect($emptyDecoded['summary']['total'])->toBe(0);
    expect($emptyDecoded['checks'])->toBe([]);
    expect($emptyDecoded['error'])->toContain('matched no checks');
});

it('emits source locations, diagnostics and replay hints for a failing required check', function (): void {
    $base = Tools::buildDirectory('verification-cli-failing');
    $project = $base . '/broken';
    Tools::copyDirectory(Tools::root() . '/tests/Fixtures/lean-runner/broken', $project);
    $manifest = writeCheckManifest($base . '/checks.json', [[
        'id' => 'broken',
        'name' => 'Broken.failed',
        'required' => true,
        'kind' => 'theorem',
        'project' => $project,
        'module' => 'RunnerBroken',
        'declaration' => 'RunnerBroken.complete',
        'timeout' => 120,
    ]]);

    $process = runFormalCli([
        'verify',
        '--manifest=' . $manifest,
        '--cache-dir=' . $base . '/cache',
        '--json',
    ]);
    $output = $process->getOutput() . $process->getErrorOutput();
    expect($process->getExitCode())->toBe(1, $output);
    $decoded = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['status'])->toBe('failed');
    expect($decoded['exitCode'])->toBe(1);
    expect($decoded['summary']['requiredFailed'])->toBe(1);
    expect($decoded['checks'][0]['status'])->toBe('elaboration_failed');
    expect($decoded['checks'][0]['passed'])->toBeFalse();
    expect($decoded['checks'][0]['locations'])->not->toBeEmpty();
    expect($decoded['checks'][0]['locations'][0]['file'])->toEndWith('RunnerBroken.lean');
    expect($decoded['checks'][0]['locations'][0]['line'])->toBe(7);
    expect($decoded['checks'][0]['diagnostics'])->not->toBeEmpty();
    expect($decoded['checks'][0]['diagnostics'][0]['severity'])->toBe('error');
    expect($decoded['checks'][0]['diagnostics'][0]['message'])->not->toBe('');
    expect($decoded['checks'][0]['replay']['command'])->toContain('--manifest=')->toContain("--filter='broken'");
});

it('reports missing tools and timeouts with exit code 1 and stable diagnostics', function (): void {
    $base = Tools::buildDirectory('verification-cli-missing-timeout');
    $project = $base . '/project';
    Tools::copyDirectory(Tools::root() . '/tests/Fixtures/lean-runner/verify', $project);
    $missingManifest = writeCheckManifest($base . '/missing.json', [[
        'id' => 'missing-lake',
        'name' => 'Missing lake toolchain',
        'required' => true,
        'kind' => 'theorem',
        'project' => $project,
        'module' => 'VerificationCases',
        'declaration' => 'VerificationCases.complete',
        'lakeBinary' => '/nonexistent/lake',
        'timeout' => 30,
    ]]);

    $missing = runFormalCli(['verify', '--manifest=' . $missingManifest, '--json']);
    $missingOutput = $missing->getOutput() . $missing->getErrorOutput();
    expect($missing->getExitCode())->toBe(1, $missingOutput);
    $missingDecoded = json_decode($missing->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($missingDecoded['checks'][0]['status'])->toBe('missing_toolchain');
    expect($missingDecoded['checks'][0]['message'])->toContain('not found');
    expect($missingDecoded['summary']['requiredFailed'])->toBe(1);

    $fake = Tools::root() . '/tests/Fixtures/fake-toolchain';
    $timeoutManifest = writeCheckManifest($base . '/timeout.json', [[
        'id' => 'hang',
        'name' => 'Hang.loop',
        'required' => true,
        'kind' => 'theorem',
        'project' => $fake . '/project',
        'module' => 'Hang',
        'declaration' => 'Hang.loop',
        'timeout' => 0.4,
        'lakeBinary' => $fake . '/hang-lake',
        'leanBinary' => $fake . '/fake-lean',
        'environment' => ['PEST_FORMAL_HANG_PID_FILE' => $base . '/child.pid'],
    ]]);
    $started = microtime(true);
    $timeout = runFormalCli(['verify', '--manifest=' . $timeoutManifest, '--json'], 30);
    $elapsed = microtime(true) - $started;
    $timeoutOutput = $timeout->getOutput() . $timeout->getErrorOutput();
    expect($timeout->getExitCode())->toBe(1, $timeoutOutput);
    expect($elapsed)->toBeLessThan(5.0);
    $timeoutDecoded = json_decode($timeout->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($timeoutDecoded['checks'][0]['status'])->toBe('timeout');
    expect($timeoutDecoded['checks'][0]['message'])->toContain('timed out');
    expect($timeoutDecoded['checks'][0]['replay']['command'])->toContain('--filter=');
});

it('emits versioned JSON errors for invalid manifests and usage errors with exit code 2', function (): void {
    $base = Tools::buildDirectory('verification-cli-usage');
    $missing = runFormalCli(['verify', '--manifest=' . $base . '/missing.json', '--json']);
    $output = $missing->getOutput() . $missing->getErrorOutput();
    expect($missing->getExitCode())->toBe(2, $output);
    $decoded = json_decode($missing->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['schema'])->toBe('pest-formal-report');
    expect($decoded['version'])->toBe(1);
    expect($decoded['status'])->toBe('error');
    expect($decoded['exitCode'])->toBe(2);
    expect($decoded['error'])->toContain('not found');

    $noManifest = runFormalCli(['verify', '--json']);
    expect($noManifest->getExitCode())->toBe(2);
    expect(json_decode($noManifest->getOutput(), true, 512, JSON_THROW_ON_ERROR)['status'])->toBe('error');
});

it('reports property checks as model_proof evidence with replay hints and optional failures', function (): void {
    $base = Tools::buildDirectory('verification-cli-property');
    $manifest = writeCheckManifest($base . '/checks.json', [
        [
            'id' => 'non-negative',
            'name' => 'non-negative property',
            'required' => true,
            'kind' => 'property',
            'spec' => Tools::root() . '/tests/Fixtures/report/property.php',
            'timeout' => 120,
        ],
        [
            'id' => 'unprovable',
            'name' => 'unprovable property',
            'required' => false,
            'kind' => 'property',
            'spec' => Tools::root() . '/tests/Fixtures/report/property-failing.php',
            'timeout' => 120,
        ],
    ]);
    $cache = $base . '/cache';

    $process = runFormalCli([
        'verify',
        '--manifest=' . $manifest,
        '--cache-dir=' . $cache,
        '--json',
    ], 180);
    $output = $process->getOutput() . $process->getErrorOutput();
    expect($process->getExitCode())->toBe(0, $output);
    $decoded = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['status'])->toBe('passed');
    expect($decoded['summary']['passed'])->toBe(1);
    expect($decoded['summary']['optionalFailed'])->toBe(1);
    expect($decoded['checks'][0]['status'])->toBe('verified');
    expect($decoded['checks'][0]['evidenceKind'])->toBe('model_proof');
    expect($decoded['checks'][0]['details']['kind'])->toBe('property');
    expect($decoded['checks'][0]['details']['property'])->toBe('report property non-negative');
    expect($decoded['checks'][0]['replay']['command'])->toContain("--filter='non-negative'");
    expect($decoded['checks'][1]['status'])->toBe('proof_failed');
    expect($decoded['checks'][1]['passed'])->toBeFalse();
    expect($decoded['checks'][1]['evidenceKind'])->toBe('model_proof');
    expect($decoded['checks'][1]['required'])->toBeFalse();
});

it('atomically replaces existing report output files with preserved permissions', function (): void {
    $base = Tools::buildDirectory('verification-cli-atomic-report');
    $project = $base . '/project';
    Tools::copyDirectory(Tools::root() . '/tests/Fixtures/lean-runner/verify', $project);
    $manifest = writeCheckManifest($base . '/checks.json', [[
        'id' => 'missing-lake',
        'name' => 'Missing lake toolchain',
        'required' => true,
        'kind' => 'theorem',
        'project' => $project,
        'module' => 'VerificationCases',
        'declaration' => 'VerificationCases.complete',
        'lakeBinary' => '/nonexistent/lake',
        'timeout' => 30,
    ]]);
    $reportFile = $base . '/report.json';
    file_put_contents($reportFile, str_repeat('stale report data ', 512));
    chmod($reportFile, 0o600);
    clearstatcache(true, $reportFile);
    $originalInode = fileinode($reportFile);

    $process = runFormalCli([
        'verify',
        '--manifest=' . $manifest,
        '--cache-dir=' . $base . '/cache',
        '--json',
        '--output=' . $reportFile,
    ]);
    $output = $process->getOutput() . $process->getErrorOutput();
    expect($process->getExitCode())->toBe(1, $output);
    $decoded = json_decode((string) file_get_contents($reportFile), true, 512, JSON_THROW_ON_ERROR);
    expect($decoded)->toBe(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR));
    expect($decoded['status'])->toBe('failed');
    expect(filesize($reportFile))->toBeLessThan(strlen(str_repeat('stale report data ', 512)));
    clearstatcache(true, $reportFile);
    expect(fileinode($reportFile))->not->toBe($originalInode);
    expect(fileperms($reportFile) & 0o777)->toBe(0o600);
    expect(glob($base . '/.report.json.*.tmp'))->toBe([]);

    $usage = runFormalCli([
        'verify',
        '--manifest=' . $base . '/missing.json',
        '--json',
        '--output=' . $reportFile,
    ]);
    expect($usage->getExitCode())->toBe(2);
    $usageDecoded = json_decode((string) file_get_contents($reportFile), true, 512, JSON_THROW_ON_ERROR);
    expect($usageDecoded['status'])->toBe('error');
    expect($usageDecoded['exitCode'])->toBe(2);
    expect(glob($base . '/.report.json.*.tmp'))->toBe([]);
});
