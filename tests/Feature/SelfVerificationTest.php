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

require_once __DIR__.'/../../fixtures/self-verification/SampleContract.php';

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
    $contract = (new MethodContractDiscovery)->discover(SampleContract::class, 'sub');

    return new PhpSelfVerificationImplementation(
        $contract,
        $fixture->translationSamples[0]->property(),
    );
}

function runSelfVerificationFixture(?string $mutant = null): \Symfony\Component\Process\Process
{
    $environment = $mutant === null ? [] : ['SELF_VERIFICATION_MUTANT' => $mutant];

    return Tools::run(
        [PHP_BINARY, selfVerificationRoot().'/fixtures/self-verification/check.php'],
        selfVerificationRoot(),
        180,
        $environment,
    );
}

it('compares actual PHP translation and reporting against the Lean model through its conformance API', function (): void {
    $fixture = selfVerificationFixture();

    expect($fixture->version)->toBe(1);
    expect($fixture->translationSamples)->toHaveCount(3);
    expect($fixture->reportingSamples)->toHaveCount(10);

    $refund = $fixture->translationSamples[0];
    expect($refund->name)->toBe('refund-cap');
    expect($refund->expectedProposition)->toBe(
        trim((string) file_get_contents(selfVerificationRoot().'/tests/Fixtures/obligations/refund-cap.proposition.txt')),
    );
    expect($refund->assignments)->toHaveCount(3);

    $report = (new SelfVerificationConformanceRunner)->run(
        $fixture,
        selfVerificationImplementation(),
    );

    expect($report->isSuccessful())->toBeTrue($report->describe());
    expect($report->translationSamples)->toBe(3);
    expect($report->matchedTranslations)->toBe(3);
    expect($report->assignmentSamples)->toBe(7);
    expect($report->matchedAssignments)->toBe(7);
    expect($report->reportingSamples)->toBe(10);
    expect($report->matchedReports)->toBe(10);
    expect($report->failures)->toBe([]);
    expect($report->summary())->toBe(
        'Self-verification conformance: 3/3 translation samples, 7/7 assignment samples, 10/10 reporting samples matched (sampled PHP conformance; separate from universally quantified Lean model proofs)',
    );
    $report->assertPassed();
});

it('runs the repository plugin from source over its own structural-induction and reporting theorems', function (): void {
    $manifestPath = selfVerificationRoot().'/lean/self-verification-manifest.json';
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
    $verifier = new TheoremVerifier;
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
    $script = $root.'/scripts/verify-self-theorems.php';
    $scriptSource = (string) file_get_contents($script);
    $inspectorSource = (string) file_get_contents($root.'/scripts/self-theorem-inspector.lean');
    $manifestPath = $root.'/lean/self-verification-manifest.json';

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
        '--manifest='.$manifestPath,
        '--project='.$root,
    ], $root, 300);
    $output = $process->getOutput().$process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('Self-verification manifest check passed: 15 theorem(s) matched reviewed names, types and allowed axioms.');
    expect($output)->toContain('PASS Formal.SelfVerification.leanTranslateBool_iff_evalBool');
    expect($output)->toContain('PASS Formal.SelfVerification.translated_obligation_sound');
    expect($output)->toContain('PASS Formal.SelfVerification.reportPolicy_proven_implie');
    expect($output)->not->toContain('FAIL ');
});

it('demonstrates red tests for reversed comparisons, timeout-as-success and a skipped theorem', function (string $mutant, array $expectedFragments): void {
    $process = runSelfVerificationFixture($mutant);
    $output = $process->getOutput().$process->getErrorOutput();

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
            '9/10 reporting samples matched',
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
    $greenOutput = $green->getOutput().$green->getErrorOutput();

    expect($green->getExitCode())->toBe(0, $greenOutput);
    expect($greenOutput)->toContain('Self-verification conformance: 3/3 translation samples, 7/7 assignment samples, 10/10 reporting samples matched');

    $fixture = selfVerificationFixture();
    $base = selfVerificationImplementation();
    $mutant = new class($base) implements SelfVerificationImplementation
    {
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

    $report = (new SelfVerificationConformanceRunner)->run($fixture, $mutant);
    expect($report->isSuccessful())->toBeFalse();
    expect($report->firstFailure()?->kind)->toBe('translation');
    expect($report->firstFailure()?->sample)->toBe('refund-cap');
    expect(fn () => $report->assertPassed())->toThrow(SelfVerificationConformanceFailed::class, 'Self-verification conformance failure');
});

it('independently rejects placeholder expected theorem types in the manifest checker', function (): void {
    $base = Tools::buildDirectory('self-verification-placeholder');
    $project = $base.'/project';
    Tools::copyDirectory(selfVerificationRoot().'/fixtures/self-verification/skipped-theorem', $project);
    Tools::removeDirectory($project.'/build');
    $manifestPath = $base.'/manifest.json';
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
        selfVerificationRoot().'/scripts/verify-self-theorems.php',
        '--manifest='.$manifestPath,
        '--project='.$project,
    ], selfVerificationRoot(), 180);
    $output = $process->getOutput().$process->getErrorOutput();

    expect($process->getExitCode())->toBe(1, $output);
    expect($output)->toContain('FAIL');
    expect($output)->toContain('closed proposition');
    expect($output)->not->toContain('PASS Skipped.present');
});
