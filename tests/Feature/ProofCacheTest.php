<?php

declare(strict_types=1);

use Pest\Formal\Cache\ArtifactCache;
use Pest\Formal\Cache\ProofInputFingerprint;
use Pest\Formal\Cache\ProofVerificationCache;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\AxiomPolicy;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationStatus;
use Symfony\Component\Process\Process;

uses()->group('lean');

function proofCacheFixture(): string
{
    return Tools::root() . '/tests/Fixtures/proof-cache';
}

/**
 * @return array<string, string|false>
 */
function proofCacheFakeEnvironment(): array
{
    return [
        'PEST_FORMAL_FAKE_LEAN' => proofCacheFixture() . '/fake/lean',
        'PEST_FORMAL_FAKE_LAKE' => proofCacheFixture() . '/fake/lake',
    ];
}

/**
 * @return array<string, string|false>
 */
function proofCacheProcessEnvironment(array $overrides = []): array
{
    $inherited = getenv();
    $environment = is_array($inherited) ? $inherited : [];

    return [...$environment, ...proofCacheFakeEnvironment(), ...$overrides];
}

function proofCacheFakeProject(string $base, string $name = 'project', bool $changedLeaf = false): string
{
    $project = $base . '/' . $name;
    Tools::copyDirectory(proofCacheFixture(), $project);
    Tools::removeDirectory($project . '/fake');

    if ($changedLeaf) {
        file_put_contents($project . '/lean/CacheRoot/CacheLeaf.lean', "namespace CacheLeaf\n\ntheorem imported : 3 + 3 = 6 := by\n  omega\n\nend CacheLeaf\n");
        file_put_contents($project . '/lean/CacheRoot/CacheMiddle.lean', "import CacheRoot.CacheLeaf\n\nnamespace CacheMiddle\n\ntheorem imported : 3 + 3 = 6 := CacheLeaf.imported\n\nend CacheMiddle\n");
        file_put_contents($project . '/lean/CacheRoot.lean', "import CacheRoot.CacheMiddle\n\nnamespace CacheRoot\n\ntheorem imported : 3 + 3 = 6 := CacheMiddle.imported\n\nend CacheRoot\n");
    }

    return $project;
}

/**
 * @param  array<string, string|false>  $environment
 * @return array{exitCode: int, output: string, decoded: array<string, mixed>|null}
 */
function proofCacheRunWorker(string $project, string $cacheDirectory, string $expected, array $environment): array
{
    $process = Tools::run([
        PHP_BINARY,
        proofCacheFixture() . '/worker.php',
        $project,
        $cacheDirectory,
        'CacheRoot.imported',
        $expected,
    ], Tools::root(), 30, proofCacheProcessEnvironment($environment));

    $output = $process->getOutput() . $process->getErrorOutput();
    $decoded = null;

    if ($process->isSuccessful() && trim($process->getOutput()) !== '') {
        $parsed = json_decode(trim($process->getOutput()), true);
        $decoded = is_array($parsed) ? $parsed : null;
    }

    return ['exitCode' => (int) $process->getExitCode(), 'output' => $output, 'decoded' => $decoded];
}

function proofCacheArtifactFiles(string $cacheDirectory): array
{
    if (! is_dir($cacheDirectory)) {
        return [];
    }

    $files = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($cacheDirectory, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if ($file->isFile() && str_ends_with($file->getFilename(), '.json')) {
            $files[] = $file->getPathname();
        }
    }

    sort($files);

    return $files;
}

it('keys reusable proof artifacts by source, imports, toolchain, options and axiom policy', function (): void {
    $base = Tools::buildDirectory('proof-cache-keys');
    $project = proofCacheFakeProject($base);
    $binaries = [
        'lean' => proofCacheFixture() . '/fake/lean',
        'lake' => proofCacheFixture() . '/fake/lake',
    ];
    $leanProject = new LeanProject($project, 'CacheRoot', leanBinary: $binaries['lean'], lakeBinary: $binaries['lake']);
    $policy = AxiomPolicy::standard();

    $baseline = ProofInputFingerprint::compute($leanProject, 'CacheRoot.imported', '2 + 2 = 4', 120.0, $policy, $binaries);
    $same = ProofInputFingerprint::compute(new LeanProject($project, 'CacheRoot', leanBinary: $binaries['lean'], lakeBinary: $binaries['lake']), 'CacheRoot.imported', '2 + 2 = 4', 120.0, AxiomPolicy::standard(), $binaries);

    expect($baseline->isComplete())->toBeTrue($baseline->incompleteReason ?? '');
    expect($baseline->fingerprint)->not->toBeNull();
    expect($baseline->fingerprint)->toBe($same->fingerprint);
    expect($baseline->components['sources'])->toHaveCount(3);

    $optionChanged = ProofInputFingerprint::compute($leanProject, 'CacheRoot.imported', '2 + 2 = 4', 60.0, $policy, $binaries);
    expect($optionChanged->fingerprint)->not->toBe($baseline->fingerprint);

    $expectedChanged = ProofInputFingerprint::compute($leanProject, 'CacheRoot.imported', '3 + 3 = 6', 120.0, $policy, $binaries);
    expect($expectedChanged->fingerprint)->not->toBe($baseline->fingerprint);

    $policyChanged = ProofInputFingerprint::compute(
        $leanProject,
        'CacheRoot.imported',
        '2 + 2 = 4',
        120.0,
        new AxiomPolicy([...AxiomPolicy::STANDARD_AXIOMS, 'CacheRoot.extraAxiom']),
        $binaries,
    );
    expect($policyChanged->fingerprint)->not->toBe($baseline->fingerprint);

    $leaf = $project . '/lean/CacheRoot/CacheLeaf.lean';
    $originalLeaf = (string) file_get_contents($leaf);
    file_put_contents($leaf, $originalLeaf . "\n-- changed transitive import\n");
    $importChanged = ProofInputFingerprint::compute($leanProject, 'CacheRoot.imported', '2 + 2 = 4', 120.0, $policy, $binaries);
    expect($importChanged->fingerprint)->not->toBe($baseline->fingerprint);

    file_put_contents($leaf, $originalLeaf);
    $toolchain = $project . '/lean-toolchain';
    file_put_contents($toolchain, trim((string) file_get_contents($toolchain)) . "\n# key test\n");
    $toolchainChanged = ProofInputFingerprint::compute($leanProject, 'CacheRoot.imported', '2 + 2 = 4', 120.0, $policy, $binaries);
    expect($toolchainChanged->fingerprint)->not->toBe($baseline->fingerprint);
});

it('disables reuse when proof inputs are incomplete', function (): void {
    $base = Tools::buildDirectory('proof-cache-incomplete');
    $project = proofCacheFakeProject($base);
    $binaries = [
        'lean' => proofCacheFixture() . '/fake/lean',
        'lake' => proofCacheFixture() . '/fake/lake',
    ];
    $leanProject = new LeanProject($project, 'CacheRoot', leanBinary: $binaries['lean'], lakeBinary: $binaries['lake']);
    $policy = AxiomPolicy::standard();

    $missingImport = ProofInputFingerprint::compute(
        new LeanProject($project, 'NoSuchModule', leanBinary: $binaries['lean'], lakeBinary: $binaries['lake']),
        'NoSuchModule.x',
        null,
        120.0,
        $policy,
        $binaries,
    );
    expect($missingImport->isComplete())->toBeFalse();
    expect($missingImport->incompleteReason)->toContain('NoSuchModule');

    file_put_contents($project . '/lean/CacheRoot.lean', "import Missing.Dependency\n\nnamespace CacheRoot\n");
    $unresolved = ProofInputFingerprint::compute($leanProject, 'CacheRoot.imported', null, 120.0, $policy, $binaries);
    expect($unresolved->isComplete())->toBeFalse();
    expect($unresolved->incompleteReason)->toContain('Missing.Dependency');

    $missingBinary = ProofInputFingerprint::compute(
        new LeanProject($project, 'CacheRoot', leanBinary: '/nonexistent/lean', lakeBinary: $binaries['lake']),
        'CacheRoot.imported',
        null,
        120.0,
        $policy,
        ['lean' => '/nonexistent/lean', 'lake' => $binaries['lake']],
    );
    expect($missingBinary->isComplete())->toBeFalse();

    $cacheDirectory = $base . '/cache';
    $missingToolchain = (new TheoremVerifier())->verify(
        new LeanProject($project, 'CacheRoot', lakeBinary: '/nonexistent/lake'),
        'CacheRoot.imported',
        cacheDirectory: $cacheDirectory,
    );
    expect($missingToolchain->status)->toBe(VerificationStatus::MissingToolchain);
    expect($missingToolchain->isCacheHit())->toBeFalse();
    expect(proofCacheArtifactFiles($cacheDirectory))->toBe([]);

    file_put_contents($project . '/lean/CacheRoot.lean', "import CacheRoot.CacheMiddle\n\nnamespace CacheRoot\n\ntheorem imported : 2 + 2 = 4 := CacheMiddle.imported\n\nend CacheRoot\n");
    unlink($project . '/lean-toolchain');
    $missingToolchainFile = ProofInputFingerprint::compute($leanProject, 'CacheRoot.imported', '2 + 2 = 4', 120.0, $policy, $binaries);
    expect($missingToolchainFile->isComplete())->toBeFalse();
    expect($missingToolchainFile->incompleteReason)->toContain('lean-toolchain');
});

it('measures cold versus warm real Lean verification and invalidates on a transitive import change', function (): void {
    $base = Tools::buildDirectory('proof-cache-real-lean');
    $project = proofCacheFakeProject($base);
    $cacheDirectory = $base . '/cache';
    $verifier = new TheoremVerifier();
    $leanProject = new LeanProject($project, 'CacheRoot');

    $coldStart = hrtime(true);
    $cold = $verifier->verify(
        $leanProject,
        'CacheRoot.imported',
        '2 + 2 = 4',
        cacheDirectory: $cacheDirectory,
    );
    $coldSeconds = (hrtime(true) - $coldStart) / 1_000_000_000;

    expect($cold->status)->toBe(VerificationStatus::Verified, $cold->describe());
    expect($cold->isCacheHit())->toBeFalse();
    expect($cold->cacheKey)->not->toBeNull();
    expect(proofCacheArtifactFiles($cacheDirectory))->toHaveCount(1);

    $warmStart = hrtime(true);
    $warm = $verifier->verify(
        $leanProject,
        'CacheRoot.imported',
        '2 + 2 = 4',
        cacheDirectory: $cacheDirectory,
    );
    $warmSeconds = (hrtime(true) - $warmStart) / 1_000_000_000;

    expect($warm->status)->toBe(VerificationStatus::Verified, $warm->describe());
    expect($warm->isCacheHit())->toBeTrue();
    expect($warm->cacheKey)->toBe($cold->cacheKey);
    expect($warm->inspection?->axioms)->toContain('propext');
    expect($warm->inspection?->statementMatches)->toBeTrue();
    expect($warmSeconds)->toBeLessThan($coldSeconds);
    expect($warmSeconds)->toBeLessThan(0.25);

    $leaf = $project . '/lean/CacheRoot/CacheLeaf.lean';
    file_put_contents($leaf, "namespace CacheLeaf\n\ntheorem imported : 2 + 2 = 4 := by\n  sorry\n\nend CacheLeaf\n");

    $invalidated = $verifier->verify(
        $leanProject,
        'CacheRoot.imported',
        '2 + 2 = 4',
        cacheDirectory: $cacheDirectory,
    );

    expect($invalidated->status)->toBe(VerificationStatus::DisallowedAxiom, $invalidated->describe());
    expect($invalidated->isCacheHit())->toBeFalse();
    expect($invalidated->cacheKey)->not->toBe($cold->cacheKey);
    expect($invalidated->disallowedAxioms)->toContain('sorryAx');
    expect(proofCacheArtifactFiles($cacheDirectory))->toHaveCount(2);
});

it('serializes simultaneous workers on one cache key without duplicate Lean work or contamination', function (): void {
    $base = Tools::buildDirectory('proof-cache-concurrent-same');
    $project = proofCacheFakeProject($base);
    $cacheDirectory = $base . '/cache';
    $log = $base . '/invocations.log';
    $environment = [
        'PEST_FORMAL_TEST_LOG' => $log,
        'PEST_FORMAL_TEST_MARKER' => 'same-key',
        'PEST_FORMAL_TEST_SLEEP' => '0.35',
    ];
    $processes = [];

    for ($index = 0; $index < 4; $index++) {
        $process = new Process([
            PHP_BINARY,
            proofCacheFixture() . '/worker.php',
            $project,
            $cacheDirectory,
            'CacheRoot.imported',
            '2 + 2 = 4',
        ], Tools::root(), proofCacheProcessEnvironment($environment), null, 30);
        $process->start();
        $processes[] = $process;
    }

    $results = [];

    foreach ($processes as $process) {
        $process->wait();
        $output = $process->getOutput() . $process->getErrorOutput();
        expect($process->getExitCode())->toBe(0, $output);
        $decoded = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
        $results[] = $decoded;
    }

    expect(array_column($results, 'status'))->toBe(['verified', 'verified', 'verified', 'verified']);
    expect(array_filter($results, static fn(array $result): bool => $result['cacheHit'] === true))->toHaveCount(3);
    expect(array_unique(array_column($results, 'cacheKey')))->toHaveCount(1);

    $lines = file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    expect($lines)->toBe(['build same-key', 'inspect same-key']);
    expect(proofCacheArtifactFiles($cacheDirectory))->toHaveCount(1);
});

it('keeps simultaneous workers for different proof inputs isolated in one cache directory', function (): void {
    $base = Tools::buildDirectory('proof-cache-concurrent-different');
    $projectA = proofCacheFakeProject($base, 'project-a');
    $projectB = proofCacheFakeProject($base, 'project-b', true);
    $cacheDirectory = $base . '/cache';
    $log = $base . '/invocations.log';
    $processes = [];
    $specs = [
        ['project' => $projectA, 'marker' => 'worker-a', 'expected' => '2 + 2 = 4', 'log' => $log],
        ['project' => $projectB, 'marker' => 'worker-b', 'expected' => '3 + 3 = 6', 'log' => $log],
    ];
    foreach ($specs as $spec) {
        $process = new Process([
            PHP_BINARY,
            proofCacheFixture() . '/worker.php',
            $spec['project'],
            $cacheDirectory,
            'CacheRoot.imported',
            $spec['expected'],
        ], Tools::root(), proofCacheProcessEnvironment([
            'PEST_FORMAL_TEST_LOG' => $spec['log'],
            'PEST_FORMAL_TEST_MARKER' => $spec['marker'],
            'PEST_FORMAL_TEST_SLEEP' => '0.25',
        ]), null, 30);
        $process->start();
        $processes[$spec['marker']] = $process;
    }

    $decoded = [];

    foreach ($processes as $marker => $process) {
        $process->wait();
        $output = $process->getOutput() . $process->getErrorOutput();
        expect($process->getExitCode())->toBe(0, $output);
        $decoded[$marker] = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
    }

    expect($decoded['worker-a']['status'])->toBe('verified');
    expect($decoded['worker-a']['expectedProposition'])->toBe('2 + 2 = 4');
    expect($decoded['worker-b']['status'])->toBe('verified');
    expect($decoded['worker-b']['expectedProposition'])->toBe('3 + 3 = 6');
    expect($decoded['worker-a']['cacheKey'])->not->toBe($decoded['worker-b']['cacheKey']);
    expect($decoded['worker-a']['cacheHit'])->toBeFalse();
    expect($decoded['worker-b']['cacheHit'])->toBeFalse();
    expect(proofCacheArtifactFiles($cacheDirectory))->toHaveCount(2);
});

it('recovers from cancellation and interrupted writes without cross-run contamination', function (): void {
    $base = Tools::buildDirectory('proof-cache-cancel');
    $project = proofCacheFakeProject($base);
    $cacheDirectory = $base . '/cache';
    $log = $base . '/cancel.log';
    $environment = proofCacheProcessEnvironment([
        'PEST_FORMAL_TEST_LOG' => $log,
        'PEST_FORMAL_TEST_MARKER' => 'cancel',
        'PEST_FORMAL_TEST_SLEEP' => '5',
    ]);
    $process = new Process([
        PHP_BINARY,
        proofCacheFixture() . '/worker.php',
        $project,
        $cacheDirectory,
        'CacheRoot.imported',
        '2 + 2 = 4',
    ], Tools::root(), $environment, null, 30);
    $process->start();
    $deadline = microtime(true) + 5.0;

    while ((! is_file($log) || trim((string) file_get_contents($log)) === '') && microtime(true) < $deadline) {
        usleep(20_000);
    }

    expect(is_file($log))->toBeTrue();
    expect(proofCacheArtifactFiles($cacheDirectory))->toBe([]);
    $process->stop(0, 9);
    expect($process->isRunning())->toBeFalse();

    $fingerprint = ProofInputFingerprint::compute(
        new LeanProject($project, 'CacheRoot', leanBinary: proofCacheFixture() . '/fake/lean', lakeBinary: proofCacheFixture() . '/fake/lake'),
        'CacheRoot.imported',
        '2 + 2 = 4',
        20.0,
        AxiomPolicy::standard(),
        ['lean' => proofCacheFixture() . '/fake/lean', 'lake' => proofCacheFixture() . '/fake/lake'],
    );
    expect($fingerprint->fingerprint)->not->toBeNull();
    $artifact = new ArtifactCache($cacheDirectory);
    $artifactPath = $artifact->artifactPath('lean-proof', (string) $fingerprint->fingerprint);
    Tools::ensureDirectory(dirname($artifactPath));
    file_put_contents($artifactPath, '{"schema":"pest-formal-cache-artifact","version":1,"truncated":');
    $orphanTemporary = $artifactPath . '.9999.deadbeef.tmp';
    file_put_contents($orphanTemporary, 'partial write');

    $started = microtime(true);
    $retry = proofCacheRunWorker($project, $cacheDirectory, '2 + 2 = 4', [
        'PEST_FORMAL_TEST_LOG' => $log,
        'PEST_FORMAL_TEST_MARKER' => 'retry',
        'PEST_FORMAL_TEST_SLEEP' => '0',
    ]);
    $elapsed = microtime(true) - $started;

    expect($retry['exitCode'])->toBe(0, $retry['output']);
    expect($retry['decoded']['status'])->toBe('verified');
    expect($retry['decoded']['cacheHit'])->toBeFalse();
    expect($elapsed)->toBeLessThan(4.0);
    expect(file_exists($orphanTemporary))->toBeFalse();
    expect(proofCacheArtifactFiles($cacheDirectory))->toHaveCount(1);
    expect($artifact->get('lean-proof', (string) $fingerprint->fingerprint))->not->toBeNull();

    $second = proofCacheRunWorker($project, $cacheDirectory, '2 + 2 = 4', [
        'PEST_FORMAL_TEST_LOG' => $log,
        'PEST_FORMAL_TEST_MARKER' => 'second',
        'PEST_FORMAL_TEST_SLEEP' => '0',
    ]);
    expect($second['exitCode'])->toBe(0, $second['output']);
    expect($second['decoded']['status'])->toBe('verified');
    expect($second['decoded']['cacheHit'])->toBeTrue();
});

it('rejects corrupt cache artifacts, ignores partial temporary files and does not store failed computations', function (): void {
    $base = Tools::buildDirectory('proof-cache-artifact');
    $cache = new ArtifactCache($base . '/cache');
    $key = hash('sha256', 'artifact-test');

    expect($cache->put('test', $key, ['value' => 1]))->toBeTrue();
    expect($cache->get('test', $key))->toBe(['value' => 1]);

    $path = $cache->artifactPath('test', $key);
    $valid = (string) file_get_contents($path);
    $decoded = json_decode($valid, true, 512, JSON_THROW_ON_ERROR);
    $decoded['payload']['value'] = 999;
    file_put_contents($path, json_encode($decoded, JSON_THROW_ON_ERROR));
    expect($cache->get('test', $key))->toBeNull();

    file_put_contents($path, substr($valid, 0, intdiv(strlen($valid), 2)));
    expect($cache->get('test', $key))->toBeNull();
    $orphan = $path . '.123.orphan.tmp';
    file_put_contents($orphan, 'partial');

    $result = $cache->remember('test', $key, static fn(): array => ['value' => 2]);
    expect($result['hit'])->toBeFalse();
    expect($result['payload'])->toBe(['value' => 2]);
    expect(file_exists($orphan))->toBeFalse();
    expect($cache->get('test', $key))->toBe(['value' => 2]);

    $otherKey = hash('sha256', 'throws');
    expect(fn() => $cache->remember('test', $otherKey, static function (): array {
        throw new RuntimeException('interrupted computation');
    }))->toThrow(RuntimeException::class);
    expect($cache->get('test', $otherKey))->toBeNull();
});

it('includes multi-modifier imports, all workspace Lean sources and verifier schema in fingerprints', function (): void {
    $base = Tools::buildDirectory('proof-cache-imports');
    $project = proofCacheFakeProject($base);
    $binaries = [
        'lean' => proofCacheFixture() . '/fake/lean',
        'lake' => proofCacheFixture() . '/fake/lake',
    ];
    $leanProject = new LeanProject($project, 'CacheRoot', leanBinary: $binaries['lean'], lakeBinary: $binaries['lake']);
    $policy = AxiomPolicy::standard();
    $main = $project . '/lean/CacheRoot.lean';
    $originalMain = (string) file_get_contents($main);

    file_put_contents($main, str_replace(
        'import CacheRoot.CacheMiddle',
        'public meta import CacheRoot.CacheMiddle',
        $originalMain,
    ));
    $fingerprint = ProofInputFingerprint::compute($leanProject, 'CacheRoot.imported', '2 + 2 = 4', 120.0, $policy, $binaries);

    expect($fingerprint->isComplete())->toBeTrue($fingerprint->incompleteReason ?? '');
    expect($fingerprint->components)->toHaveKey('verifier');
    expect($fingerprint->components['verifier']['driverSha256'])->toMatch('/^[0-9a-f]{64}$/');
    expect(array_column($fingerprint->components['sources'], 'path'))
        ->toContain('lean/CacheRoot.lean', 'lean/CacheRoot/CacheMiddle.lean', 'lean/CacheRoot/CacheLeaf.lean');
    expect(array_column($fingerprint->components['workspaceSources'], 'path'))
        ->toContain('lean/CacheRoot.lean', 'lean/CacheRoot/CacheMiddle.lean', 'lean/CacheRoot/CacheLeaf.lean');

    file_put_contents($main, str_replace(
        'import CacheRoot.CacheMiddle',
        'import all CacheRoot.CacheMiddle',
        $originalMain,
    ));
    $importAll = ProofInputFingerprint::compute($leanProject, 'CacheRoot.imported', '2 + 2 = 4', 120.0, $policy, $binaries);
    expect($importAll->isComplete())->toBeTrue($importAll->incompleteReason ?? '');
    expect($importAll->components['sources'])->toHaveCount(3);

    $leaf = $project . '/lean/CacheRoot/CacheLeaf.lean';
    $originalLeaf = (string) file_get_contents($leaf);

    file_put_contents($leaf, $originalLeaf . "\n-- changed workspace leaf\n");
    $changedLeaf = ProofInputFingerprint::compute($leanProject, 'CacheRoot.imported', '2 + 2 = 4', 120.0, $policy, $binaries);
    expect($changedLeaf->fingerprint)->not->toBe($importAll->fingerprint);

    file_put_contents($leaf, $originalLeaf);
    file_put_contents($main, "private import CacheRoot.CacheMiddle\n\nnamespace CacheRoot\n");
    $unparseable = ProofInputFingerprint::compute($leanProject, 'CacheRoot.imported', '2 + 2 = 4', 120.0, $policy, $binaries);
    expect($unparseable->isComplete())->toBeFalse();
    expect($unparseable->incompleteReason)->toContain('unparseable or unsupported import');

    file_put_contents($main, $originalMain);
});

it('invalidates the cache when Dep changes to sorry through a multi-modifier import', function (): void {
    $base = Tools::buildDirectory('proof-cache-multi-modifier-real');
    $project = $base . '/project';
    Tools::ensureDirectory($project . '/lean');
    file_put_contents($project . '/lakefile.toml', "name = \"cachemod\"\nversion = \"0.1.0\"\ndefaultTargets = [\"Main\"]\n\n[[lean_lib]]\nname = \"Main\"\nsrcDir = \"lean\"\nroots = [\"Dep\", \"Main\"]\n");
    file_put_contents($project . '/lean-toolchain', "leanprover/lean4:v4.37.1\n");
    file_put_contents($project . '/lean/Main.lean', "module\npublic meta import Dep\npublic theorem Main.main : 1 + 1 = 2 := dep\n");
    $depPath = $project . '/lean/Dep.lean';
    file_put_contents($depPath, "module\npublic theorem dep : 1 + 1 = 2 := by decide\n");
    $cacheDirectory = $base . '/cache';
    $leanProject = new LeanProject($project, 'Main', timeoutSeconds: 120.0);
    $verifier = new TheoremVerifier();

    $fingerprint = ProofInputFingerprint::compute(
        $leanProject,
        'Main.main',
        '1 + 1 = 2',
        120.0,
        AxiomPolicy::standard(),
        (new \Pest\Formal\Lean\LeanRunner())->resolveToolchainPaths($leanProject),
    );
    expect($fingerprint->isComplete())->toBeTrue($fingerprint->incompleteReason ?? '');
    expect(array_column($fingerprint->components['sources'], 'path'))->toContain('lean/Dep.lean');

    $first = $verifier->verify($leanProject, 'Main.main', '1 + 1 = 2', cacheDirectory: $cacheDirectory);
    expect($first->status)->toBe(VerificationStatus::Verified, $first->describe());
    expect($first->isCacheHit())->toBeFalse();

    file_put_contents($depPath, "module\npublic theorem dep : 1 + 1 = 2 := by sorry\n");
    $second = $verifier->verify($leanProject, 'Main.main', '1 + 1 = 2', cacheDirectory: $cacheDirectory);

    expect($second->status)->toBe(VerificationStatus::DisallowedAxiom, $second->describe());
    expect($second->isVerified())->toBeFalse();
    expect($second->isCacheHit())->toBeFalse();
    expect($second->disallowedAxioms)->toContain('sorryAx');
    expect($second->cacheKey)->not->toBe($first->cacheKey);
});

it('caches elaboration failures only when Lean diagnostics are present and never caches process or satisfiability failures', function (): void {
    $elaborationWithoutDiagnostics = new \Pest\Formal\Verification\VerificationResult(
        status: VerificationStatus::ElaborationFailed,
        module: 'Broken',
        declaration: 'Broken.failed',
        message: 'Lean build failed without diagnostics.',
    );
    $elaborationWithDiagnostics = new \Pest\Formal\Verification\VerificationResult(
        status: VerificationStatus::ElaborationFailed,
        module: 'Broken',
        declaration: 'Broken.failed',
        diagnostics: [
            new \Pest\Formal\Lean\Diagnostic(
                \Pest\Formal\Lean\DiagnosticSeverity::Error,
                new \Pest\Formal\Lean\SourceLocation('/project/Broken.lean', 4, 2),
                'unsolved goals',
                'Broken.lean:4:2: error: unsolved goals',
            ),
        ],
    );

    expect(ProofVerificationCache::isCacheable($elaborationWithoutDiagnostics))->toBeFalse();
    expect(ProofVerificationCache::isCacheable($elaborationWithDiagnostics))->toBeTrue();
    expect(ProofVerificationCache::isCacheable(new \Pest\Formal\Verification\VerificationResult(
        status: VerificationStatus::ProcessFailure,
        module: 'Broken',
        declaration: 'Broken.failed',
    )))->toBeFalse();
    expect(ProofVerificationCache::isCacheable(new \Pest\Formal\Verification\VerificationResult(
        status: VerificationStatus::SatisfiabilityUnknown,
        module: 'GeneratedObligation',
        declaration: 'GeneratedObligation.obligation_x',
    )))->toBeFalse();
});
