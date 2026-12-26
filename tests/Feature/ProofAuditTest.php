<?php

declare(strict_types=1);

use Pest\Formal\Cache\ArtifactCache;
use Pest\Formal\Cache\ProofInputFingerprint;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Lean\DeclarationInspection;
use Pest\Formal\Lean\DeclarationKind;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Lean\LeanRunner;
use Pest\Formal\Property\PropertyVerifier;
use Pest\Formal\Report\CheckDefinition;
use Pest\Formal\Report\CheckKind;
use Pest\Formal\Report\ContractEvidenceReporter;
use Pest\Formal\Report\ContractEvidenceKind;
use Pest\Formal\Report\VerificationReportRunner;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\AxiomPolicy;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Verification\VerificationResult;
use Pest\Formal\Verification\VerificationStatus;

use function PestFormalFixture\ProofAudit\unsupportedBooleanNegation;
use function PestFormalFixture\ProofAudit\unsupportedFunctionCall;
use function PestFormalFixture\ProofAudit\unsupportedLooseComparison;
use function PestFormalFixture\ProofAudit\unsupportedMultiplication;
use function PestFormalFixture\ProofAudit\vacuousBooleanFalse;
use function PestFormalFixture\ProofAudit\vacuousEqualityContradiction;
use function PestFormalFixture\ProofAudit\vacuousIntegerContradiction;

require_once __DIR__ . '/../../fixtures/contracts/ContractMethods.php';
require_once __DIR__ . '/../../fixtures/proof-audit/Properties.php';

uses()->group('lean');

function proofAuditProject(string $name): string
{
    $base = Tools::buildDirectory($name);
    $project = $base . '/project';
    Tools::copyDirectory(Tools::root() . '/fixtures/proof-audit/lean', $project);

    return $project;
}

function proofAuditContract(): \Pest\Formal\Contract\MethodContract
{
    return (new MethodContractDiscovery())->discover(\PestFormalFixture\Contracts\SubtractionAttributes::class, 'sub');
}

it('rejects vacuous assumptions in the adversarial proof audit fixtures', function (): void {
    $base = Tools::buildDirectory('proof-audit-vacuous');
    $verifier = new PropertyVerifier();

    $integer = $verifier->verify(vacuousIntegerContradiction(), temporaryBaseDirectory: $base . '/integer');
    expect($integer->status)->toBe(VerificationStatus::ContradictoryAssumptions);
    expect($integer->isVerified())->toBeFalse();

    $equality = $verifier->verify(vacuousEqualityContradiction(), temporaryBaseDirectory: $base . '/equality');
    expect($equality->status)->toBe(VerificationStatus::ContradictoryAssumptions);
    expect($equality->isVerified())->toBeFalse();

    $boolean = $verifier->verify(vacuousBooleanFalse(), temporaryBaseDirectory: $base . '/boolean');
    expect($boolean->status)->toBe(VerificationStatus::ContradictoryAssumptions);
    expect($boolean->isVerified())->toBeFalse();
});

it('rejects mismatched declarations, propositions, axioms and malformed verification evidence', function (): void {
    $project = proofAuditProject('proof-audit-mismatch');
    $definition = new LeanProject($project, 'Audit', timeoutSeconds: 120.0);
    $verifier = new TheoremVerifier();

    $mismatch = $verifier->verify($definition, 'Audit.cap', '2 + 2 = 5', cacheEnabled: false);
    expect($mismatch->status)->toBe(VerificationStatus::StatementMismatch);
    expect($mismatch->isVerified())->toBeFalse();

    $missing = $verifier->verify($definition, 'Audit.doesNotExist', '2 + 2 = 4', cacheEnabled: false);
    expect($missing->status)->toBe(VerificationStatus::DeclarationNotFound);
    expect($missing->isVerified())->toBeFalse();

    $axiom = $verifier->verify($definition, 'Audit.usesUntrusted', '2 + 2 = 4', cacheEnabled: false);
    expect($axiom->status)->toBe(VerificationStatus::DisallowedAxiom);
    expect($axiom->disallowedAxioms)->toContain('Audit.untrusted');
    expect($axiom->isVerified())->toBeFalse();

    $sorry = $verifier->verify($definition, 'Audit.unfinished', '1 + 1 = 2', cacheEnabled: false);
    expect($sorry->status)->toBe(VerificationStatus::DisallowedAxiom);
    expect($sorry->disallowedAxioms)->toContain('sorryAx');

    $malformedCases = [
        new VerificationResult(
            status: VerificationStatus::Verified,
            module: 'Formal',
            declaration: 'Formal.fake',
            expectedProposition: 'True',
            inspection: new DeclarationInspection('Formal.other', DeclarationKind::Theorem, 'True', ['propext'], true),
        ),
        new VerificationResult(
            status: VerificationStatus::Verified,
            module: 'Formal',
            declaration: 'Formal.fake',
            expectedProposition: 'True',
            inspection: new DeclarationInspection('Formal.fake', DeclarationKind::Definition, 'True', ['propext'], true),
        ),
        new VerificationResult(
            status: VerificationStatus::Verified,
            module: 'Formal',
            declaration: 'Formal.fake',
            expectedProposition: 'True',
            inspection: new DeclarationInspection('Formal.fake', DeclarationKind::Theorem, 'True', ['sorryAx'], true),
        ),
        new VerificationResult(
            status: VerificationStatus::Verified,
            module: 'Formal',
            declaration: 'Formal.fake',
            expectedProposition: 'True',
            inspection: new DeclarationInspection('Formal.fake', DeclarationKind::Theorem, 'True', ['propext'], false),
        ),
        new VerificationResult(
            status: VerificationStatus::Verified,
            module: 'Formal',
            declaration: 'Formal.fake',
            expectedProposition: 'True',
        ),
    ];

    foreach ($malformedCases as $malformed) {
        expect($malformed->isVerified())->toBeFalse();
        expect(\Pest\Formal\Verification\VerificationOutcome::fromVerificationResult($malformed)->status)
            ->toBe(VerificationOutcomeStatus::InvalidSpecification);
    }

    $contract = proofAuditContract();
    $property = vacuousIntegerContradiction();
    $reporter = new ContractEvidenceReporter();

    foreach ($malformedCases as $malformed) {
        $evidence = $reporter->modelProof($contract, $property, $malformed);
        expect($evidence->kind)->toBe(ContractEvidenceKind::ModelProof);
        expect($evidence->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
        expect($evidence->isSuccessful())->toBeFalse();
    }

    $verifiedForOtherProperty = new VerificationResult(
        status: VerificationStatus::Verified,
        module: 'GeneratedObligation',
        declaration: 'PestFormalGenerated.obligation_other',
        expectedProposition: '∀ (v0_x : Int), (True → (v0_x > 1))',
        inspection: new DeclarationInspection(
            'PestFormalGenerated.obligation_other',
            DeclarationKind::Theorem,
            '∀ (v0_x : Int), (True → (v0_x > 1))',
            ['propext'],
            true,
        ),
    );
    expect($verifiedForOtherProperty->isVerified())->toBeTrue();
    $mismatchedEvidence = $reporter->modelProof($contract, $property, $verifiedForOtherProperty);
    expect($mismatchedEvidence->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($mismatchedEvidence->isSuccessful())->toBeFalse();
});

it('rejects stale cache artifacts and stale method-source proof evidence', function (): void {
    $projectDirectory = proofAuditProject('proof-audit-stale-cache');
    $project = new LeanProject($projectDirectory, 'Audit', timeoutSeconds: 120.0);
    $cacheDirectory = dirname($projectDirectory) . '/cache';
    $verifier = new TheoremVerifier();

    $binaries = (new LeanRunner())->resolveToolchainPaths($project);
    expect($binaries)->not->toBeNull();
    $policy = AxiomPolicy::standard();
    $capKey = ProofInputFingerprint::compute($project, 'Audit.cap', '2 + 2 = 4', 120.0, $policy, $binaries)->fingerprint;
    $otherKey = ProofInputFingerprint::compute($project, 'Audit.other', '1 + 1 = 2', 120.0, $policy, $binaries)->fingerprint;
    expect($capKey)->toBeString();
    expect($otherKey)->toBeString();

    $cap = $verifier->verify($project, 'Audit.cap', '2 + 2 = 4', cacheDirectory: $cacheDirectory);
    expect($cap->status)->toBe(VerificationStatus::Verified, $cap->describe());
    expect($cap->isVerified())->toBeTrue();
    expect($cap->isCacheHit())->toBeFalse();

    $cache = new ArtifactCache($cacheDirectory);
    $capArtifact = $cache->artifactPath('lean-proof', (string) $capKey);
    $otherArtifact = $cache->artifactPath('lean-proof', (string) $otherKey);
    Tools::ensureDirectory(dirname($otherArtifact));
    copy($capArtifact, $otherArtifact);

    $other = $verifier->verify($project, 'Audit.other', '1 + 1 = 2', cacheDirectory: $cacheDirectory);
    expect($other->status)->toBe(VerificationStatus::Verified, $other->describe());
    expect($other->isCacheHit())->toBeFalse();
    expect($other->declaration)->toBe('Audit.other');
    expect($other->inspection?->name)->toBe('Audit.other');
    expect($other->cacheKey)->toBe($otherKey);

    $leanFile = $projectDirectory . '/lean/Audit.lean';
    file_put_contents(
        $leanFile,
        str_replace(
            "theorem other : 1 + 1 = 2 := by\n  omega",
            "theorem other : 1 + 1 = 2 := by\n  sorry",
            (string) file_get_contents($leanFile),
        ),
    );

    $stale = $verifier->verify($project, 'Audit.other', '1 + 1 = 2', cacheDirectory: $cacheDirectory);
    expect($stale->status)->toBe(VerificationStatus::DisallowedAxiom, $stale->describe());
    expect($stale->isVerified())->toBeFalse();
    expect($stale->isCacheHit())->toBeFalse();
    expect($stale->disallowedAxioms)->toContain('sorryAx');

    $contract = proofAuditContract();
    $property = vacuousIntegerContradiction();
    $source = $contract->source;
    $currentSource = new \Pest\Formal\Source\MethodSource(
        className: $source->className,
        methodName: $source->methodName,
        file: $source->file,
        fileHash: $source->fileHash,
        signature: $source->signature,
        signatureHash: $source->signatureHash,
        bodyHash: hash('sha256', $source->bodyHash . '|changed'),
        fingerprint: hash('sha256', $source->fingerprint . '|changed'),
        span: $source->span,
    );
    $verified = new VerificationResult(
        status: VerificationStatus::Verified,
        module: 'GeneratedObligation',
        declaration: 'PestFormalGenerated.obligation_other',
        expectedProposition: 'True',
        inspection: new DeclarationInspection(
            'PestFormalGenerated.obligation_other',
            DeclarationKind::Theorem,
            'True',
            ['propext'],
            true,
        ),
    );
    $staleEvidence = (new ContractEvidenceReporter())->modelProof($contract, $property, $verified, currentSource: $currentSource);
    expect($staleEvidence->status)->toBe(VerificationOutcomeStatus::Unsupported);
    expect($staleEvidence->isSuccessful())->toBeFalse();
    expect($staleEvidence->details['sourceChange'])->toContain('bodyChanged=yes');
});

it('rejects unsupported syntax with source locations and never reports it as passed', function (): void {
    $factories = [
        'multiplication' => unsupportedMultiplication(...),
        'boolean negation' => unsupportedBooleanNegation(...),
        'function call' => unsupportedFunctionCall(...),
        'loose comparison' => unsupportedLooseComparison(...),
    ];

    foreach ($factories as $name => $factory) {
        try {
            $factory();
            $this->fail("Unsupported syntax ({$name}) was accepted.");
        } catch (ParseException $exception) {
            expect($exception->span)->not->toBeNull($name);
            expect($exception->span?->file)->toContain('Properties.php');
        }
    }

    $runner = new VerificationReportRunner(cacheEnabled: false);
    $check = new CheckDefinition(
        id: 'unsupported',
        name: 'unsupported syntax',
        required: true,
        kind: CheckKind::Property,
        specPath: Tools::root() . '/fixtures/proof-audit/unsupported-property.php',
    );
    $reportCheck = $runner->runCheck($check);
    expect($reportCheck->status)->toBe('invalid_specification');
    expect($reportCheck->passed)->toBeFalse();
    expect($reportCheck->message)->toContain('not supported');

    $report = $runner->run([$check]);
    expect($report->exitCode->value)->toBe(1);
    expect($report->checks[0]->passed)->toBeFalse();
});
