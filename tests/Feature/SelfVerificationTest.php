<?php

declare(strict_types=1);

use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\SelfVerification\PhpSelfVerificationImplementation;
use Pest\Formal\SelfVerification\SelfVerificationConformanceFailed;
use Pest\Formal\SelfVerification\SelfVerificationConformanceRunner;
use Pest\Formal\SelfVerification\SelfVerificationExporter;
use Pest\Formal\SelfVerification\SelfVerificationImplementation;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationStatus;
use PestFormalFixture\SelfVerification\SampleContract;

require_once __DIR__ . '/../../fixtures/self-verification/SampleContract.php';

uses()->group('lean');

function selfVerificationRoot(): string
{
    return Tools::root();
}

function selfVerificationFixture(): \Pest\Formal\SelfVerification\SelfVerificationFixture
{
    static $fixture = null;

    if (! $fixture instanceof \Pest\Formal\SelfVerification\SelfVerificationFixture) {
        $fixture = (new SelfVerificationExporter(projectDirectory: selfVerificationRoot()))->export();
    }

    return $fixture;
}

function selfVerificationImplementation(): PhpSelfVerificationImplementation
{
    $fixture = selfVerificationFixture();
    $contract = (new MethodContractDiscovery())->discover(SampleContract::class, 'sub');

    return new PhpSelfVerificationImplementation(
        $contract,
        $fixture->translationSamples[2]->property(),
    );
}

function runSelfVerificationFixture(?string $mutant = null): \Symfony\Component\Process\Process
{
    $environment = $mutant === null ? [] : ['SELF_VERIFICATION_MUTANT' => $mutant];

    return Tools::run(
        [PHP_BINARY, selfVerificationRoot() . '/fixtures/self-verification/check.php'],
        selfVerificationRoot(),
        180,
        $environment,
    );
}

it('compares actual PHP translation and reporting against the Lean model through its conformance API', function (): void {
    $fixture = selfVerificationFixture();

    expect($fixture->version)->toBe(1);
    expect($fixture->translationSamples)->toHaveCount(4);
    expect($fixture->reportingSamples)->toHaveCount(17);

    $refund = $fixture->translationSamples[0];
    expect($refund->name)->toBe('refund-cap');
    expect($refund->expectedProposition)->toBe(
        trim((string) file_get_contents(selfVerificationRoot() . '/tests/Fixtures/obligations/refund-cap.proposition.txt')),
    );
    expect($refund->assignments)->toHaveCount(3);

    $hygienic = $fixture->translationSamples[3];
    expect($hygienic->name)->toBe('hygienic-underscores');
    expect($hygienic->expectedProposition)->toContain('(v0_x : Int) (v1_x : Int) (v2_x : Int) (v3_v0_x : Int)');

    $report = (new SelfVerificationConformanceRunner())->run(
        $fixture,
        selfVerificationImplementation(),
    );

    expect($report->isSuccessful())->toBeTrue($report->describe());
    expect($report->translationSamples)->toBe(4);
    expect($report->matchedTranslations)->toBe(4);
    expect($report->assignmentSamples)->toBe(9);
    expect($report->matchedAssignments)->toBe(9);
    expect($report->reportingSamples)->toBe(17);
    expect($report->matchedReports)->toBe(17);
    expect($report->failures)->toBe([]);
    expect($report->summary())->toBe(
        'Self-verification conformance: 4/4 translation samples, 9/9 assignment samples, 17/17 reporting samples matched (sampled PHP conformance; separate from universally quantified Lean model proofs)',
    );
    $report->assertPassed();
});

it('rejects complete evidence for an unrelated request and reports search-only refutations', function (): void {
    $fixture = selfVerificationFixture();
    $samples = [];

    foreach ($fixture->reportingSamples as $sample) {
        $samples[$sample->name] = $sample;
    }

    $implementation = selfVerificationImplementation();

    expect($samples['complete-requested']->expectedStatus)->toBe('proven');
    expect($implementation->report($samples['complete-requested']))->toBe('proven');
    expect($samples['unrelated-request']->expectedStatus)->toBe('invalid_specification');
    expect($implementation->report($samples['unrelated-request']))->toBe('invalid_specification');
    expect($samples['search-only']->expectedStatus)->toBe('refuted');
    expect($implementation->report($samples['search-only']))->toBe('refuted');
    expect($samples['search-only-unknown']->expectedStatus)->toBe('unknown');
    expect($implementation->report($samples['search-only-unknown']))->toBe('unknown');
    expect($samples['search-only-timeout']->expectedStatus)->toBe('timeout');
    expect($implementation->report($samples['search-only-timeout']))->toBe('timeout');
    expect($samples['search-only-invalid']->expectedStatus)->toBe('invalid_specification');
    expect($implementation->report($samples['search-only-invalid']))->toBe('invalid_specification');
    expect($samples['mismatched-declaration']->expectedStatus)->toBe('invalid_specification');
    expect($implementation->report($samples['mismatched-declaration']))->toBe('invalid_specification');
    expect($samples['mismatched-property-declaration']->expectedStatus)->toBe('invalid_specification');
    expect($implementation->report($samples['mismatched-property-declaration']))->toBe('invalid_specification');
    expect($samples['mismatched-property-proposition']->expectedStatus)->toBe('invalid_specification');
    expect($implementation->report($samples['mismatched-property-proposition']))->toBe('invalid_specification');
    expect($samples['stale-mismatched-property']->expectedStatus)->toBe('invalid_specification');
    expect($implementation->report($samples['stale-mismatched-property']))->toBe('invalid_specification');
    expect($samples['rejected-custom-axiom']->expectedStatus)->toBe('invalid_specification');
    expect($samples['stale-evidence']->expectedStatus)->toBe('unsupported');
    expect($samples['timeout']->expectedStatus)->toBe('timeout');
});

it('runs the repository plugin from source over its own structural-induction and reporting theorems', function (): void {
    $manifestPath = selfVerificationRoot() . '/lean/self-verification-manifest.json';
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
    $verifier = new TheoremVerifier();
    $project = new LeanProject(selfVerificationRoot(), 'Formal', timeoutSeconds: 120);

    expect($manifest['requiredTheorems'])->not->toBeEmpty();
    expect($manifest['allowedAxioms'])->toBe(['propext', 'Classical.choice', 'Quot.sound']);

    foreach ($manifest['requiredTheorems'] as $entry) {
        $result = $verifier->verify(
            project: $project,
            declaration: $entry['name'],
            expectedProposition: $entry['type'],
            cacheEnabled: false,
        );

        expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
        expect($result->isVerified())->toBeTrue();
        expect($result->inspection?->statementMatches)->toBeTrue();
        expect($result->disallowedAxioms)->toBe([]);
        expect(array_diff($result->inspection?->axioms ?? [], $manifest['allowedAxioms']))->toBe([]);
    }
});

it('independently checks the reviewed manifest with pinned Lean without plugin verdicts or cache', function (): void {
    $root = selfVerificationRoot();
    $script = $root . '/scripts/verify-self-theorems.php';
    $scriptSource = (string) file_get_contents($script);
    $inspectorSource = (string) file_get_contents($root . '/scripts/self-theorem-inspector.lean');
    $manifestPath = $root . '/lean/self-verification-manifest.json';

    expect($scriptSource)->not->toContain('vendor/autoload.php');
    expect($scriptSource)->not->toContain('Pest\\Formal');
    expect($scriptSource)->not->toContain('.formal-cache');
    expect($inspectorSource)->not->toContain('Pest\\Formal');
    expect($scriptSource)->toContain('lake');
    expect($inspectorSource)->toContain('collectAxioms');
    expect($inspectorSource)->toContain('isDefEq');

    $process = Tools::run([
        PHP_BINARY,
        $script,
        '--manifest=' . $manifestPath,
        '--project=' . $root,
    ], $root, 300);
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('Self-verification manifest check passed: 15 theorem(s) matched reviewed names, types and allowed axioms.');
    expect($output)->toContain('PASS Formal.SelfVerification.leanTranslateBool_iff_evalBool');
    expect($output)->toContain('PASS Formal.SelfVerification.translated_obligation_sound');
    expect($output)->toContain('PASS Formal.SelfVerification.reportPolicy_proven_implie');
    expect($output)->not->toContain('FAIL ');
});

it('demonstrates red tests for reversed comparisons, timeout-as-success and a skipped theorem', function (string $mutant, array $expectedFragments): void {
    $process = runSelfVerificationFixture($mutant);
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(1, $output);

    foreach ($expectedFragments as $fragment) {
        expect($output)->toContain($fragment);
    }
})->with([
    'reversed comparison' => [
        'reversed-comparison',
        [
            'Kind: translation',
            'Sample: refund-cap',
            'Expected: ∀ (v0_captured : Int)',
            'Observed: ∀ (v0_captured : Int)',
            '≤ v1_y',
            '≥ v0_captured',
            "Replay: lake env lean --run lean/Formal/SelfVerificationFixture.lean",
        ],
    ],
    'timeout mapped to proven' => [
        'timeout-as-proven',
        [
            'Kind: reporting',
            'Sample: timeout',
            'Expected: timeout',
            'Observed: proven',
            '15/17 reporting samples matched',
        ],
    ],
    'skipped theorem' => [
        'skipped-theorem',
        [
            'PASS Skipped.present',
            'Missing required theorem: Skipped.required',
            'Independent self-verification theorem check failed',
        ],
    ],
]);

it('passes the green self-verification fixture and exposes a red-test failure object', function (): void {
    $green = runSelfVerificationFixture();
    $greenOutput = $green->getOutput() . $green->getErrorOutput();

    expect($green->getExitCode())->toBe(0, $greenOutput);
    expect($greenOutput)->toContain('Self-verification conformance: 4/4 translation samples, 9/9 assignment samples, 17/17 reporting samples matched');

    $fixture = selfVerificationFixture();
    $base = selfVerificationImplementation();
    $mutant = new class ($base) implements SelfVerificationImplementation {
        public function __construct(private readonly SelfVerificationImplementation $inner) {}

        public function translate(\Pest\Formal\SelfVerification\SelfVerificationTranslationSample $sample): string
        {
            return strtr($this->inner->translate($sample), ['≤' => '≥']);
        }

        public function evaluate(\Pest\Formal\SelfVerification\SelfVerificationTranslationSample $sample, \Pest\Formal\SelfVerification\SelfVerificationAssignment $assignment): array
        {
            return $this->inner->evaluate($sample, $assignment);
        }

        public function report(\Pest\Formal\SelfVerification\SelfVerificationReportingSample $sample): string
        {
            return $this->inner->report($sample);
        }
    };

    $report = (new SelfVerificationConformanceRunner())->run($fixture, $mutant);
    expect($report->isSuccessful())->toBeFalse();
    expect($report->firstFailure()?->kind)->toBe('translation');
    expect($report->firstFailure()?->sample)->toBe('refund-cap');
    expect(fn() => $report->assertPassed())->toThrow(SelfVerificationConformanceFailed::class, 'Self-verification conformance failure');
});

it('independently rejects placeholder expected theorem types in the manifest checker', function (): void {
    $base = Tools::buildDirectory('self-verification-placeholder');
    $project = $base . '/project';
    Tools::copyDirectory(selfVerificationRoot() . '/fixtures/self-verification/skipped-theorem', $project);
    Tools::removeDirectory($project . '/build');
    $manifestPath = $base . '/manifest.json';
    file_put_contents($manifestPath, json_encode([
        'schema' => 'pest-formal-self-verification-manifest',
        'version' => 1,
        'module' => 'Skipped',
        'allowedAxioms' => ['propext', 'Classical.choice', 'Quot.sound'],
        'requiredTheorems' => [
            ['name' => 'Skipped.present', 'type' => '_', 'required' => true],
        ],
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

    $process = Tools::run([
        PHP_BINARY,
        selfVerificationRoot() . '/scripts/verify-self-theorems.php',
        '--manifest=' . $manifestPath,
        '--project=' . $project,
    ], selfVerificationRoot(), 180);
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(1, $output);
    expect($output)->toContain('FAIL');
    expect($output)->toContain('closed proposition');
    expect($output)->not->toContain('PASS Skipped.present');
});

function selfVerificationProcessIsAlive(int $pid): bool
{
    $proc = "/proc/{$pid}/stat";

    if (is_file($proc)) {
        $stat = (string) file_get_contents($proc);

        if (preg_match('/\)\s+Z\s/', $stat) === 1) {
            return false;
        }
    }

    if (function_exists('posix_kill')) {
        return @posix_kill($pid, 0);
    }

    return file_exists($proc);
}

it('times out the independent checker boundedly, kills its process group and cleans run files', function (): void {
    $base = Tools::buildDirectory('self-verification-timeout');
    $project = $base . '/project';
    Tools::ensureDirectory($project);
    $fakeBin = $base . '/fake-bin';
    Tools::ensureDirectory($fakeBin);
    $pidFile = $base . '/child.pid';
    $manifestPath = $base . '/manifest.json';
    file_put_contents($manifestPath, json_encode([
        'schema' => 'pest-formal-self-verification-manifest',
        'version' => 1,
        'module' => 'Skipped',
        'allowedAxioms' => ['propext', 'Classical.choice', 'Quot.sound'],
        'requiredTheorems' => [
            ['name' => 'Skipped.present', 'type' => '2 + 2 = 4', 'required' => true],
        ],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($fakeBin . '/lake', "#!/bin/sh\nsleep 60 &\nchild=\$!\nprintf '%s\\n' \"\$child\" > \"\$PEST_FORMAL_HANG_PID_FILE\"\nwait \"\$child\"\n");
    chmod($fakeBin . '/lake', 0o755);
    $environment = getenv();
    $environment = is_array($environment) ? $environment : [];
    $environment['PATH'] = $fakeBin . PATH_SEPARATOR . ($environment['PATH'] ?? '');
    $environment['PEST_FORMAL_HANG_PID_FILE'] = $pidFile;

    $started = microtime(true);
    $process = Tools::run([
        PHP_BINARY,
        selfVerificationRoot() . '/scripts/verify-self-theorems.php',
        '--manifest=' . $manifestPath,
        '--project=' . $project,
        '--no-build',
        '--timeout=0.5',
    ], selfVerificationRoot(), 30, $environment);
    $elapsed = microtime(true) - $started;
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(1, $output);
    expect($elapsed)->toBeLessThan(5.0);
    expect($output)->toContain('timed out after 0.5 seconds');
    expect(is_file($pidFile))->toBeTrue();
    $childPid = (int) trim((string) file_get_contents($pidFile));
    expect($childPid)->toBeGreaterThan(0);
    $deadline = microtime(true) + 2.0;

    while (selfVerificationProcessIsAlive($childPid) && microtime(true) < $deadline) {
        usleep(20_000);
    }

    expect(selfVerificationProcessIsAlive($childPid))->toBeFalse();
    expect(glob($project . '/build/self-verification/run-*') ?: [])->toBe([]);
    expect(is_file($project . '/build/self-verification/CheckSelfTheorems.lean'))->toBeFalse();
});

it('uses unique per-run checker files for concurrent manifests and cleans them up', function (): void {
    $base = Tools::buildDirectory('self-verification-concurrent');
    $project = $base . '/project';
    Tools::ensureDirectory($project);
    $fakeBin = $base . '/fake-bin';
    Tools::ensureDirectory($fakeBin);
    $lakeSource = "#!/bin/sh\n"
        . "path=\"\$3\"\n"
        . "if [ ! -f \"\$path\" ]; then echo MISSING; exit 2; fi\n"
        . "echo \"CHECKER:\$path\"\n"
        . "if grep -q '3 + 3 = 6' \"\$path\"; then echo MANIFEST:B; else echo MANIFEST:A; fi\n"
        . "sleep 0.4\n"
        . "exit 0\n";
    file_put_contents($fakeBin . '/lake', $lakeSource);
    chmod($fakeBin . '/lake', 0o755);
    $manifests = [];

    foreach (['A' => '2 + 2 = 4', 'B' => '3 + 3 = 6'] as $name => $type) {
        $path = $base . '/manifest-' . $name . '.json';
        file_put_contents($path, json_encode([
            'schema' => 'pest-formal-self-verification-manifest',
            'version' => 1,
            'module' => 'Skipped',
            'allowedAxioms' => ['propext', 'Classical.choice', 'Quot.sound'],
            'requiredTheorems' => [
                ['name' => 'Skipped.present', 'type' => $type, 'required' => true],
            ],
        ], JSON_THROW_ON_ERROR));
        $manifests[$name] = $path;
    }

    $environment = getenv();
    $environment = is_array($environment) ? $environment : [];
    $environment['PATH'] = $fakeBin . PATH_SEPARATOR . ($environment['PATH'] ?? '');
    $processes = [];

    foreach ($manifests as $name => $path) {
        $process = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            selfVerificationRoot() . '/scripts/verify-self-theorems.php',
            '--manifest=' . $path,
            '--project=' . $project,
            '--no-build',
            '--timeout=10',
        ], selfVerificationRoot(), $environment, null, 30);
        $process->start();
        $processes[$name] = $process;
    }

    $paths = [];

    foreach ($processes as $name => $process) {
        $process->wait();
        $output = $process->getOutput() . $process->getErrorOutput();
        expect($process->getExitCode())->toBe(0, $output);
        expect($output)->toContain('MANIFEST:' . $name);
        expect(preg_match('/^CHECKER:(.+)$/m', $output, $matches))->toBe(1, $output);
        $paths[$name] = $matches[1];
        expect($matches[1])->toContain('/build/self-verification/run-');
    }

    expect($paths['A'])->not->toBe($paths['B']);
    expect(glob($project . '/build/self-verification/run-*') ?: [])->toBe([]);
    expect(glob($project . '/build/self-verification/*.lean') ?: [])->toBe([]);
});
