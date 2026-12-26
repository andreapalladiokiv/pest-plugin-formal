<?php

declare(strict_types=1);

use Pest\Formal\Contract\ContractRegistry;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Lean\DeclarationInspection;
use Pest\Formal\Lean\DeclarationKind;
use Pest\Formal\Obligation\LeanObligationGenerator;
use Pest\Formal\Property\PropertyVerifier;
use Pest\Formal\Report\ContractCheckFailed;
use Pest\Formal\Report\ContractEvidenceKind;
use Pest\Formal\Report\ContractEvidenceReporter;
use Pest\Formal\Report\ContractReport;
use Pest\Formal\Source\ExtractionStatus;
use Pest\Formal\Source\MethodExtraction;
use Pest\Formal\Source\MethodSource;
use Pest\Formal\Source\StraightLineMethodExtractor;
use Pest\Formal\Source\SubtractionModelAdapter;
use Pest\Formal\Source\SourceTranslationAssessment;
use Pest\Formal\Source\TranslationDecision;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Verification\VerificationResult;
use Pest\Formal\Verification\VerificationStatus;
use PestFormalFixture\Contracts\Broken;
use PestFormalFixture\Contracts\ProvableSubtractionContract;
use PestFormalFixture\Contracts\ReservedResult;
use PestFormalFixture\Contracts\SubtractionAttributes;
use PestFormalFixture\Contracts\ThrowingSubtractionContract;
use PestFormalFixture\Extraction\SideEffectMethod;
use PestFormalFixture\PhpSemantics\SubtractionMethod;
use Review\SourceOther\OtherSub;

require_once __DIR__ . '/../../fixtures/contracts/ContractMethods.php';
require_once __DIR__ . '/../../fixtures/source-extraction/ExtractionMethods.php';
require_once __DIR__ . '/../../fixtures/php-semantics/src/ArithmeticMethods.php';
require_once __DIR__ . '/../../fixtures/source-extraction/OtherSource.php';

beforeEach(function (): void {
    ContractRegistry::resetDefault();
});

it('reports contract specification consistency without claiming a method proof', function (): void {
    $contract = (new MethodContractDiscovery())->discover(ProvableSubtractionContract::class, 'sub');
    $property = (new PropertyParser())->parse(
        'bounded subtraction keeps the declared bound',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('b', ExpressionType::Integer),
        ],
        fn($a, $b) => 0 <= $b,
        fn($a, $b) => 0 <= $b,
    );
    $base = Tools::buildDirectory('contract-evidence-model-proof');
    $verification = (new PropertyVerifier())->verify($property, temporaryBaseDirectory: $base);
    expect($verification->isVerified())->toBeTrue($verification->describe());

    $reporter = new ContractEvidenceReporter();
    $evidence = $reporter->modelProof(
        $contract,
        $property,
        $verification,
        extraAssumptions: ['unbounded mathematical integers (pest-formal.unbounded-integers v1)'],
    );

    expect($evidence->kind)->toBe(ContractEvidenceKind::ModelProof);
    expect($evidence->status)->toBe(VerificationOutcomeStatus::SpecificationConsistent);
    expect($evidence->experimental)->toBeFalse();
    expect($evidence->isSuccessful())->toBeFalse();
    expect($evidence->contract->fingerprint())->toBe($contract->fingerprint());
    expect($evidence->assumptions)->toBe([
        '(0 <= $b)',
        'unbounded mathematical integers (pest-formal.unbounded-integers v1)',
    ]);
    expect($evidence->failureLocation?->file)->toBe($contract->source->file);
    expect($evidence->details['correspondenceProblem'])->toBeNull();
    expect($evidence->details['claim'])->toBe('specification_consistency');
    expect($evidence->details['methodVerified'])->toBeFalse();
    expect($evidence->details['resultModel'])->toBe('unsupported');
    expect($evidence->details['resultConstrained'])->toBeFalse();
    expect($evidence->describe())->toContain('Evidence: model_proof');
    expect($evidence->describe())->toContain('Status: specification_consistent');
    expect($evidence->describe())->toContain('Method: ' . ProvableSubtractionContract::class . '::sub');
    expect($evidence->describe())->toContain('Source: ' . $contract->source->file . ':');
    expect($evidence->describe())->toContain('Contract: ' . $contract->fingerprint());
    expect($evidence->describe())->toContain('Assumptions:')->toContain('  - (0 <= $b)');
    expect($evidence->describe())->toContain('Contract specification consistency only');
    expect($evidence->describe())->toContain('NOT evidence about the PHP method body');
    expect($evidence->toArray()['kind'])->toBe('model_proof');
    expect($evidence->toArray()['status'])->toBe('specification_consistent');
    expect($evidence->toArray()['method'])->toBe(ProvableSubtractionContract::class . '::sub');
    expect($evidence->toArray()['assumptions'])->toContain('(0 <= $b)');

    $report = (new ContractReport($contract))->add($evidence);
    expect($report->isSuccessful())->toBeFalse();
    expect($report->evidenceOf(ContractEvidenceKind::ModelProof))->toBe([$evidence]);
    expect($report->describe())->toContain('Contract report')
        ->toContain('Evidence: model_proof')
        ->toContain('Status: specification_consistent');
    expect(fn() => $report->assertPassed())->toThrow(ContractCheckFailed::class, 'specification_consistent');
})->group('lean');

function verifiedResultForProperty(PropertySpecification $property): VerificationResult
{
    $obligation = (new LeanObligationGenerator())->generate($property);

    return new VerificationResult(
        status: VerificationStatus::Verified,
        module: $obligation->module,
        declaration: $obligation->declaration,
        expectedProposition: $obligation->proposition,
        inspection: new DeclarationInspection(
            name: $obligation->declaration,
            kind: DeclarationKind::Theorem,
            proposition: $obligation->proposition,
            axioms: [],
            statementMatches: true,
        ),
    );
}

it('rejects model proofs whose property bindings or assumptions do not correspond to the contract', function (): void {
    $contract = (new MethodContractDiscovery())->discover(SubtractionAttributes::class, 'sub');
    $reporter = new ContractEvidenceReporter();

    $unrelated = (new PropertyParser())->parse(
        'unrelated property',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => $x >= 0,
        fn($x) => $x >= 0,
    );
    $unrelatedEvidence = $reporter->modelProof($contract, $unrelated, verifiedResultForProperty($unrelated));
    expect($unrelatedEvidence->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($unrelatedEvidence->isSuccessful())->toBeFalse();
    expect($unrelatedEvidence->details['correspondenceProblem'])->toContain('property is missing contract parameter $a');
    expect($unrelatedEvidence->assumptions)->toContain('($x >= 0)');

    $extraAssumption = (new PropertyParser())->parse(
        'extra assumption',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('b', ExpressionType::Integer),
            new VariableBinding('result', ExpressionType::Integer),
        ],
        fn($a, $b, $result) => 0 <= $b && $a >= 0,
        fn($a, $b, $result) => $result === $a - $b,
    );
    $extraEvidence = $reporter->modelProof($contract, $extraAssumption, verifiedResultForProperty($extraAssumption));
    expect($extraEvidence->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($extraEvidence->isSuccessful())->toBeFalse();
    expect($extraEvidence->details['correspondenceProblem'])->toContain('does not correspond');

    $wrongResultType = (new PropertyParser())->parse(
        'wrong result type',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('b', ExpressionType::Integer),
            new VariableBinding('result', ExpressionType::Boolean),
        ],
        fn($a, $b, $result) => 0 <= $b,
        fn($a, $b, $result) => $result,
    );
    $wrongEvidence = $reporter->modelProof($contract, $wrongResultType, verifiedResultForProperty($wrongResultType));
    expect($wrongEvidence->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($wrongEvidence->isSuccessful())->toBeFalse();
    expect($wrongEvidence->details['correspondenceProblem'])->toContain('result binding has type boolean');
});

it('rejects model proofs with unrelated conclusions, missing result bindings or contract Ensures used as assumptions', function (): void {
    $contract = (new MethodContractDiscovery())->discover(SubtractionAttributes::class, 'sub');
    $reporter = new ContractEvidenceReporter();

    $missingResult = (new PropertyParser())->parse(
        'tautology without result binding',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('b', ExpressionType::Integer),
        ],
        fn($a, $b) => 0 <= $b,
        fn($a, $b) => $a === $a,
    );
    $missingEvidence = $reporter->modelProof($contract, $missingResult, verifiedResultForProperty($missingResult));
    expect($missingEvidence->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($missingEvidence->isSuccessful())->toBeFalse();
    expect($missingEvidence->details['correspondenceProblem'])
        ->toContain('missing a contract result binding');

    $unrelatedConclusion = (new PropertyParser())->parse(
        'unrelated tautology conclusion',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('b', ExpressionType::Integer),
            new VariableBinding('result', ExpressionType::Integer),
        ],
        fn($a, $b, $result) => 0 <= $b,
        fn($a, $b, $result) => $a === $a,
    );
    $unrelatedEvidence = $reporter->modelProof($contract, $unrelatedConclusion, verifiedResultForProperty($unrelatedConclusion));
    expect($unrelatedEvidence->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($unrelatedEvidence->isSuccessful())->toBeFalse();
    expect($unrelatedEvidence->details['correspondenceProblem'])
        ->toContain('property conclusion')
        ->toContain('does not correspond to contract Ensures');

    $circularAssumption = (new PropertyParser())->parse(
        'contract Ensures used as assumption',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('b', ExpressionType::Integer),
            new VariableBinding('result', ExpressionType::Integer),
        ],
        fn($a, $b, $result) => 0 <= $b && $result === $a - $b,
        fn($a, $b, $result) => $result === $a - $b,
    );
    $circularEvidence = $reporter->modelProof($contract, $circularAssumption, verifiedResultForProperty($circularAssumption));
    expect($circularEvidence->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($circularEvidence->isSuccessful())->toBeFalse();
    expect($circularEvidence->details['correspondenceProblem'])
        ->toContain('does not correspond to a contract Requires clause');

    $corresponding = (new PropertyParser())->parse(
        'corresponding subtraction contract property',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('b', ExpressionType::Integer),
            new VariableBinding('result', ExpressionType::Integer),
        ],
        fn($a, $b, $result) => 0 <= $b,
        fn($a, $b, $result) => $result === $a - $b,
    );
    $correspondingEvidence = $reporter->modelProof($contract, $corresponding, verifiedResultForProperty($corresponding));
    expect($correspondingEvidence->status)->toBe(VerificationOutcomeStatus::Unsupported);
    expect($correspondingEvidence->isSuccessful())->toBeFalse();
    expect($correspondingEvidence->details['correspondenceProblem'])->toBeNull();
    expect($correspondingEvidence->details['resultConstrained'])->toBeTrue();
    expect($correspondingEvidence->details['resultModel'])->toBe('unsupported');
    expect($correspondingEvidence->summary)->toContain('explicit result models');
    expect($correspondingEvidence->summary)->toContain('unsupported in 1.0');
});

it('regresses result-dependent postconditions as non-method evidence', function (): void {
    $contract = (new MethodContractDiscovery())->discover(SubtractionAttributes::class, 'sub');
    $property = (new PropertyParser())->parse(
        'result-dependent subtraction postcondition',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('b', ExpressionType::Integer),
            new VariableBinding('result', ExpressionType::Integer),
        ],
        fn($a, $b, $result) => 0 <= $b,
        fn($a, $b, $result) => $result === $a - $b,
    );
    $verification = (new PropertyVerifier())->verify(
        $property,
        temporaryBaseDirectory: Tools::buildDirectory('contract-evidence-result-postcondition'),
    );
    expect($verification->isVerified())->toBeFalse($verification->describe());

    $reporter = new ContractEvidenceReporter();
    $evidence = $reporter->modelProof($contract, $property, $verification);
    expect($evidence->status)->toBe(VerificationOutcomeStatus::Unknown);
    expect($evidence->status)->not->toBe(VerificationOutcomeStatus::Proven);
    expect($evidence->isSuccessful())->toBeFalse();
    expect($evidence->details['claim'])->toBe('specification_consistency');
    expect($evidence->details['methodVerified'])->toBeFalse();
    expect($evidence->details['resultConstrained'])->toBeTrue();
    expect($evidence->details['resultModel'])->toBe('unsupported');
    expect($evidence->summary)->toContain('explicit result models are unsupported');
    expect($evidence->summary)->toContain('no claim about the PHP method body');

    $injectedVerified = $reporter->modelProof($contract, $property, verifiedResultForProperty($property));
    expect($injectedVerified->status)->toBe(VerificationOutcomeStatus::Unsupported);
    expect($injectedVerified->isSuccessful())->toBeFalse();
    expect($injectedVerified->summary)->toContain('postcondition that constrains the method result');
    expect($injectedVerified->summary)->toContain('not evidence about the PHP method body');
})->group('lean');

it('reports a throwing method with a result-independent postcondition as specification consistency only', function (): void {
    $contract = (new MethodContractDiscovery())->discover(ThrowingSubtractionContract::class, 'sub');
    $property = (new PropertyParser())->parse(
        'result-independent postcondition',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('b', ExpressionType::Integer),
        ],
        fn($a, $b) => 0 <= $b,
        fn($a, $b) => 0 <= $b,
    );
    $verification = (new PropertyVerifier())->verify(
        $property,
        temporaryBaseDirectory: Tools::buildDirectory('contract-evidence-spec-consistency'),
    );
    expect($verification->isVerified())->toBeTrue($verification->describe());

    $reporter = new ContractEvidenceReporter();
    $evidence = $reporter->modelProof($contract, $property, $verification);
    expect($evidence->status)->toBe(VerificationOutcomeStatus::SpecificationConsistent);
    expect($evidence->status)->not->toBe(VerificationOutcomeStatus::Proven);
    expect($evidence->isSuccessful())->toBeFalse();
    expect($evidence->details['claim'])->toBe('specification_consistency');
    expect($evidence->details['methodVerified'])->toBeFalse();
    expect($evidence->details['resultConstrained'])->toBeFalse();
    expect($evidence->details['resultModel'])->toBe('unsupported');
    expect($evidence->summary)->toContain('Contract specification consistency only');
    expect($evidence->summary)->toContain('does not constrain the method result');
    expect($evidence->summary)->toContain('NOT evidence about the PHP method body');
    expect($evidence->describe())->toContain('Status: specification_consistent');
    expect($evidence->describe())->toContain(ThrowingSubtractionContract::class . '::sub');

    $report = (new ContractReport($contract))->add($evidence);
    expect($report->isSuccessful())->toBeFalse();
    expect(fn() => $report->assertPassed())->toThrow(ContractCheckFailed::class, 'specification_consistent');

    $typedProperty = $reporter->propertyProof($contract, $property, $verification);
    expect($typedProperty->status)->toBe(VerificationOutcomeStatus::Proven);
    expect($typedProperty->isSuccessful())->toBeTrue();
    expect($typedProperty->details['claim'])->toBe('typed_property');
    expect($typedProperty->details['methodVerified'])->toBeFalse();
    expect($typedProperty->summary)->toContain('property proof only');
    expect($typedProperty->summary)->toContain('not method-contract evidence');
    expect($typedProperty->summary)->toContain('no claim about the PHP method body');

    $propertyOnlyReport = (new ContractReport($contract))->add($typedProperty);
    expect($propertyOnlyReport->isSuccessful())->toBeFalse();
    expect($propertyOnlyReport->firstFailure())->toBeNull();

    try {
        $propertyOnlyReport->assertPassed();
        $this->fail('Expected an incomplete contract report failure.');
    } catch (ContractCheckFailed $exception) {
        expect($exception->evidence)->toBeNull();
        expect($exception->getMessage())
            ->toContain('no evidence about the method itself')
            ->toContain('sampledPhpCheck()')
            ->not->toContain('Status: proven')
            ->not->toContain('Lean verified typed property');
    }
})->group('lean');

it('does not let typed property proofs make a contract report successful for a throwing method (#47)', function (): void {
    $contract = (new MethodContractDiscovery())->discover(Broken::class, 'sub');
    $property = (new PropertyParser())->parse(
        'reflexive lower bound property',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('b', ExpressionType::Integer),
        ],
        fn($a, $b) => 0 <= $b,
        fn($a, $b) => 0 <= $b,
    );
    $verification = (new PropertyVerifier())->verify(
        $property,
        temporaryBaseDirectory: Tools::buildDirectory('contract-evidence-issue-47'),
    );
    expect($verification->isVerified())->toBeTrue($verification->describe());

    $evidence = (new ContractEvidenceReporter())->propertyProof($contract, $property, $verification);
    expect($evidence->kind)->toBe(ContractEvidenceKind::ModelProof);
    expect($evidence->status)->toBe(VerificationOutcomeStatus::Proven);
    expect($evidence->details['claim'])->toBe('typed_property');
    expect($evidence->details['methodVerified'])->toBeFalse();

    $report = (new ContractReport($contract))->add($evidence);
    expect($report->evidence())->toBe([$evidence]);
    expect($report->isSuccessful())->toBeFalse();
    expect($report->firstFailure())->toBeNull();

    try {
        $report->assertPassed();
        $this->fail('Expected an incomplete contract report failure.');
    } catch (ContractCheckFailed $exception) {
        expect($exception->evidence)->toBeNull();
        expect($exception->getMessage())
            ->toContain('no evidence about the method itself')
            ->toContain('sampledPhpCheck()')
            ->not->toContain('Status: proven')
            ->not->toContain('Lean verified typed property');
    }
})->group('lean');

it('fails with method, contract, source location and assumptions when a model proof fails', function (): void {
    $contract = (new MethodContractDiscovery())->discover(SubtractionAttributes::class, 'sub');
    $property = (new PropertyParser())->parse(
        'failed model proof',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('b', ExpressionType::Integer),
            new VariableBinding('result', ExpressionType::Integer),
        ],
        fn($a, $b, $result) => 0 <= $b,
        fn($a, $b, $result) => $result === $a - $b,
    );
    $failedVerification = new VerificationResult(
        status: VerificationStatus::ProofFailed,
        module: 'GeneratedObligation',
        declaration: 'PestFormalGenerated.obligation_failed',
        message: 'Lean could not prove the generated obligation.',
    );
    $evidence = (new ContractEvidenceReporter())->modelProof($contract, $property, $failedVerification);

    expect($evidence->isSuccessful())->toBeFalse();
    expect($evidence->status)->toBe(VerificationOutcomeStatus::Unknown);
    expect($evidence->failureLocation?->file)->toBe($contract->source->file);
    expect($evidence->failureLocation?->startLine)->toBe($contract->source->span->startLine);
    expect($evidence->describe())->toContain('Method: ' . SubtractionAttributes::class . '::sub');
    expect($evidence->describe())->toContain('Contract: ' . $contract->fingerprint());
    expect($evidence->describe())->toContain('Source: ' . $contract->source->file . ':');
    expect($evidence->describe())->toContain('Assumptions:')->toContain('  - (0 <= $b)');
    expect($evidence->describe())->toContain('Failure location: ' . $contract->source->span->format());

    $report = (new ContractReport($contract))->add($evidence);
    expect($report->isSuccessful())->toBeFalse();

    try {
        $report->assertPassed();
        $this->fail('Expected a contract check failure.');
    } catch (ContractCheckFailed $exception) {
        expect($exception->evidence)->toBe($evidence);
        expect($exception->getMessage())->toContain('Method: ' . SubtractionAttributes::class . '::sub');
        expect($exception->getMessage())->toContain('Contract: ' . $contract->fingerprint());
        expect($exception->getMessage())->toContain('Source: ' . $contract->source->file . ':');
        expect($exception->getMessage())->toContain('  - (0 <= $b)');
        expect($exception->getMessage())->toContain('Failure location: ');
    }
});

it('distinguishes sampled PHP checks from proofs and maps failures to method source', function (): void {
    $source = MethodSource::resolve(SubtractionMethod::class, 'sub');
    $contract = (new SubtractionModelAdapter())->adapt($source);
    $reporter = new ContractEvidenceReporter();

    $passing = $reporter->sampledPhpCheck(
        contract: $contract,
        method: fn(int $a, int $b): int => $a - $b,
        samples: [
            ['a' => 5, 'b' => 3],
            ['a' => 5, 'b' => -1],
        ],
        extraAssumptions: ['sample inputs are concrete PHP ints executed by the fixture'],
    );

    expect($passing->kind)->toBe(ContractEvidenceKind::SampledPhpCheck);
    expect($passing->status)->toBe(VerificationOutcomeStatus::Unknown);
    expect($passing->experimental)->toBeFalse();
    expect($passing->isSuccessful())->toBeTrue();
    expect($passing->details['checkedSamples'])->toBe(1);
    expect($passing->details['passedSamples'])->toBe(1);
    expect($passing->details['failedSamples'])->toBe(0);
    expect($passing->details['skippedSamples'])->toBe(1);
    expect($passing->describe())->toContain('Evidence: sampled_php_check');
    expect($passing->describe())->toContain('not a universal proof');
    expect($passing->describe())->toContain('Samples: checked=1 passed=1 failed=0 skipped=1');
    expect($passing->describe())->toContain('sample inputs are concrete PHP ints executed by the fixture');

    $failing = $reporter->sampledPhpCheck(
        contract: $contract,
        method: fn(int $a, int $b): int => $a + $b,
        samples: [['a' => 5, 'b' => 3]],
    );

    expect($failing->kind)->toBe(ContractEvidenceKind::SampledPhpCheck);
    expect($failing->status)->toBe(VerificationOutcomeStatus::Refuted);
    expect($failing->isSuccessful())->toBeFalse();
    expect($failing->failureLocation?->file)->toBe($contract->source->file);
    expect($failing->failureLocation?->startLine)->toBe($contract->source->span->startLine);
    expect($failing->details['failure']['kind'])->toBe('postcondition');
    expect($failing->details['failure']['result'])->toBe('8');
    expect($failing->describe())->toContain('Method: ' . SubtractionMethod::class . '::sub');
    expect($failing->describe())->toContain('Contract: ' . $contract->fingerprint());
    expect($failing->describe())->toContain('Source: ' . $contract->source->file . ':');
    expect($failing->describe())->toContain('Assumptions:')->toContain('  - (0 <= $b)');
    expect($failing->describe())->toContain('Failure location: ' . $contract->source->span->format());
    expect($failing->describe())->toContain('Samples: checked=1 passed=0 failed=1 skipped=0');
    expect($failing->describe())->toContain('postcondition');

    $throwing = $reporter->sampledPhpCheck(
        contract: $contract,
        method: fn(int $a, int $b): int => throw new TypeError('simulated strict return failure'),
        samples: [['a' => 5, 'b' => 3]],
    );
    expect($throwing->status)->toBe(VerificationOutcomeStatus::Refuted);
    expect($throwing->details['failure']['kind'])->toBe('php_error');
    expect($throwing->details['failure']['error'])->toContain('TypeError: simulated strict return failure');
    expect($throwing->describe())->toContain('php_error');

    $report = (new ContractReport($contract))->add($passing)->add($failing);
    expect($report->isSuccessful())->toBeFalse();
    expect($report->evidenceOf(ContractEvidenceKind::SampledPhpCheck))->toHaveCount(2);

    try {
        $report->assertPassed();
        $this->fail('Expected failure.');
    } catch (ContractCheckFailed $exception) {
        expect($exception->getMessage())->toContain('Method: ' . SubtractionMethod::class . '::sub');
        expect($exception->getMessage())->toContain('Contract: ' . $contract->fingerprint());
        expect($exception->getMessage())->toContain('Source: ' . $contract->source->file . ':');
        expect($exception->getMessage())->toContain('  - (0 <= $b)');
        expect($exception->getMessage())->toContain('Failure location: ');
    }
});

it('normalizes associative sample keys to zero-based failure indices', function (): void {
    $source = MethodSource::resolve(SubtractionMethod::class, 'sub');
    $contract = (new SubtractionModelAdapter())->adapt($source);
    $evidence = (new ContractEvidenceReporter())->sampledPhpCheck(
        contract: $contract,
        method: fn(int $a, int $b): int => $a + $b,
        samples: ['first' => ['a' => 5, 'b' => 3]],
    );

    expect($evidence->status)->toBe(VerificationOutcomeStatus::Refuted);
    expect($evidence->details['failure']['index'])->toBe(0);
    expect($evidence->summary)->toContain('sample index 0')
        ->not->toContain('sample index first');
});

it('keeps unvalidated translated obligations experimental and unsupported', function (): void {
    $source = MethodSource::resolve(SubtractionMethod::class, 'sub');
    $contract = (new SubtractionModelAdapter())->adapt($source);
    $extraction = (new StraightLineMethodExtractor())->extract(SubtractionMethod::class, 'sub');
    $verifiedResult = new VerificationResult(
        status: VerificationStatus::Verified,
        module: 'GeneratedObligation',
        declaration: 'PestFormalGenerated.obligation_translated',
        inspection: null,
        message: 'hypothetical verifier result',
    );
    $reporter = new ContractEvidenceReporter();
    $evidence = $reporter->translatedObligation($contract, $extraction, $verifiedResult);

    expect($extraction->isExtracted())->toBeTrue();
    expect($extraction->isProofEligible())->toBeFalse();
    expect($evidence->kind)->toBe(ContractEvidenceKind::TranslatedObligation);
    expect($evidence->experimental)->toBeTrue();
    expect($evidence->status)->toBe(VerificationOutcomeStatus::Unsupported);
    expect($evidence->isSuccessful())->toBeFalse();
    expect($evidence->failureLocation?->file)->toBe($source->file);
    expect($evidence->failureLocation?->startLine)->toBe($extraction->expression?->span()?->startLine);
    expect($evidence->assumptions)->toContain('(0 <= $b)');
    expect($evidence->assumptions)->toContain('automatic PHP source translation is experimental/no_go (ADR 0001)');
    expect($evidence->describe())->toContain('Evidence: translated_obligation');
    expect($evidence->describe())->toContain('Experimental: yes');
    expect($evidence->describe())->toContain('no-go in ADR 0001');
    expect($evidence->describe())->toContain('Method: ' . SubtractionMethod::class . '::sub');
    expect($evidence->describe())->toContain('Contract: ' . $contract->fingerprint());
    expect($evidence->describe())->toContain('Source: ' . $source->file . ':');
    expect($evidence->describe())->toContain('Assumptions:')->toContain('  - (0 <= $b)');
    expect($evidence->describe())->toContain('Failure location: ');
    expect($evidence->toArray()['experimental'])->toBeTrue();

    $rejectedContract = (new MethodContractDiscovery())->discover(SideEffectMethod::class, 'mutationStatement');
    expect($rejectedContract->isModelOnly())->toBeTrue();
    $rejectedExtraction = (new StraightLineMethodExtractor())->extract(SideEffectMethod::class, 'mutationStatement');
    $rejectedEvidence = $reporter->translatedObligation($rejectedContract, $rejectedExtraction);
    expect($rejectedEvidence->status)->toBe(VerificationOutcomeStatus::Unsupported);
    expect($rejectedEvidence->experimental)->toBeTrue();
    expect($rejectedEvidence->details['rejectionCode'])->toBe('side_effect');
    expect($rejectedEvidence->failureLocation?->startLine)->toBe($rejectedExtraction->rejection?->span->startLine);
    expect($rejectedEvidence->describe())->toContain('source extraction rejected');
    expect($rejectedEvidence->describe())->toContain('Side effects');

    $report = (new ContractReport($contract))->add($evidence);
    expect($report->isSuccessful())->toBeFalse();
    expect(fn() => $report->assertPassed())->toThrow(ContractCheckFailed::class, 'translated_obligation');
});

it('marks contract evidence stale when class modifiers or contract attributes change', function (): void {
    $directory = Tools::buildDirectory('contract-source-class-changes');
    $file = $directory . '/ModifierChange.php';
    $initial = <<<'PHP'
<?php

declare(strict_types=1);

namespace PestFormalFixture\EvidenceModifiers;

final class ModifierChange
{
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}
PHP;
    file_put_contents($file, $initial . "\n");
    require_once $file;
    $class = \PestFormalFixture\EvidenceModifiers\ModifierChange::class;
    $oldSource = MethodSource::resolve($class, 'sub');
    $contract = (new SubtractionModelAdapter())->adapt($oldSource);
    $reporter = new ContractEvidenceReporter();
    $samples = [['a' => 5, 'b' => 3]];

    file_put_contents($file, str_replace('final class ModifierChange', 'class ModifierChange', $initial) . "\n");
    $nonFinal = MethodSource::resolve($class, 'sub');
    $modifierChange = $nonFinal->changesFrom($oldSource);
    expect($nonFinal->fingerprint)->not->toBe($oldSource->fingerprint);
    expect($modifierChange->fileChanged)->toBeTrue();
    expect($modifierChange->bodyChanged)->toBeFalse();
    expect($modifierChange->fingerprintChanged)->toBeTrue();
    expect($modifierChange->hasChanged())->toBeTrue();

    $staleModifier = $reporter->sampledPhpCheck(
        $contract,
        fn(int $a, int $b): int => $a - $b,
        $samples,
        currentSource: $nonFinal,
    );
    expect($staleModifier->status)->toBe(VerificationOutcomeStatus::Unsupported);
    expect($staleModifier->isSuccessful())->toBeFalse();
    expect($staleModifier->details['sourceChange'])->toContain('fileChanged=yes')
        ->toContain('fingerprintChanged=yes');

    $withAttribute = str_replace(
        "    public function sub(int \$a, int \$b): int",
        "    #[\\Pest\\Formal\\Contract\\Requires('0 <= \$b')]\n    public function sub(int \$a, int \$b): int",
        $initial,
    );
    file_put_contents($file, $withAttribute . "\n");
    $attributed = MethodSource::resolve($class, 'sub');
    expect($attributed->fingerprint)->not->toBe($oldSource->fingerprint);
    expect($attributed->methodAttributesHash)->not->toBe($oldSource->methodAttributesHash);
    expect($attributed->changesFrom($oldSource)->hasChanged())->toBeTrue();

    $staleAttribute = $reporter->sampledPhpCheck(
        $contract,
        fn(int $a, int $b): int => $a - $b,
        $samples,
        currentSource: $attributed,
    );
    expect($staleAttribute->status)->toBe(VerificationOutcomeStatus::Unsupported);
    expect($staleAttribute->isSuccessful())->toBeFalse();
    expect($staleAttribute->details['sourceChange'])->toContain('fingerprintChanged=yes');

    file_put_contents($file, $initial . "\n");
    $removedAttribute = MethodSource::resolve($class, 'sub');
    expect($removedAttribute->fingerprint)->toBe($oldSource->fingerprint);
    expect($removedAttribute->changesFrom($attributed)->hasChanged())->toBeTrue();
    expect($removedAttribute->changesFrom($attributed)->fingerprintChanged)->toBeTrue();
});

it('requires approved translated obligations to match the expected generated obligation', function (): void {
    $approved = new SourceTranslationAssessment(decision: TranslationDecision::Go);
    $source = MethodSource::resolve(SubtractionMethod::class, 'sub');
    $contract = (new SubtractionModelAdapter())->adapt($source);
    $extraction = (new StraightLineMethodExtractor(assessment: $approved))->extract(SubtractionMethod::class, 'sub');
    expect($extraction->translationApproved)->toBeTrue();

    $reporter = new ContractEvidenceReporter(assessment: $approved);
    $wrong = $reporter->translatedObligation(
        $contract,
        $extraction,
        new VerificationResult(
            status: VerificationStatus::Verified,
            module: 'GeneratedObligation',
            declaration: 'PestFormalGenerated.obligation_translated',
            expectedProposition: 'True',
            inspection: new DeclarationInspection(
                'PestFormalGenerated.obligation_translated',
                DeclarationKind::Theorem,
                'True',
                ['propext'],
                true,
            ),
        ),
    );
    expect($wrong->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($wrong->isSuccessful())->toBeFalse();
    expect($wrong->details['obligationMatches'])->toBeFalse();
    expect($wrong->summary)->toContain('does not match the expected translated obligation');

    $declaration = $wrong->details['expectedDeclaration'];
    $proposition = $wrong->details['expectedProposition'];
    expect($declaration)->toBeString()->not->toBe('');
    expect($proposition)->toBeString()->not->toBe('');

    $matching = $reporter->translatedObligation(
        $contract,
        $extraction,
        new VerificationResult(
            status: VerificationStatus::Verified,
            module: 'GeneratedObligation',
            declaration: $declaration,
            expectedProposition: $proposition,
            inspection: new DeclarationInspection(
                $declaration,
                DeclarationKind::Theorem,
                $proposition,
                ['propext'],
                true,
            ),
        ),
    );
    expect($matching->status)->toBe(VerificationOutcomeStatus::Proven);
    expect($matching->isSuccessful())->toBeTrue();
    expect($matching->experimental)->toBeFalse();
    expect($matching->failureLocation)->toBeNull();
    expect($matching->details['obligationMatches'])->toBeTrue();
});

it('rejects approved translated obligations from another method source or with mismatched bindings', function (): void {
    $approved = new SourceTranslationAssessment(decision: TranslationDecision::Go);
    $source = MethodSource::resolve(SubtractionMethod::class, 'sub');
    $contract = (new SubtractionModelAdapter())->adapt($source);
    $reporter = new ContractEvidenceReporter(assessment: $approved);

    $wrongExtraction = (new StraightLineMethodExtractor(assessment: $approved))->extract(OtherSub::class, 'sub');
    expect($wrongExtraction->translationApproved)->toBeTrue();

    $wrongProperty = (new PropertyParser())->parse(
        'translated source with wrong target',
        $wrongExtraction->bindings,
        fn($a, $b) => 0 <= $b,
        fn($a, $b) => $a + $b === $a - $b,
    );
    $wrongEvidence = $reporter->translatedObligation(
        $contract,
        $wrongExtraction,
        verifiedResultForProperty($wrongProperty),
    );

    expect($wrongEvidence->kind)->toBe(ContractEvidenceKind::TranslatedObligation);
    expect($wrongEvidence->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($wrongEvidence->isSuccessful())->toBeFalse();
    expect($wrongEvidence->details['correspondenceProblem'])
        ->toContain('target')
        ->toContain(OtherSub::class . '::sub')
        ->toContain(SubtractionMethod::class . '::sub');
    expect($wrongEvidence->summary)->toContain('extracted source does not correspond');

    $matchingExtraction = (new StraightLineMethodExtractor(assessment: $approved))->extract(SubtractionMethod::class, 'sub');
    $wrongBindings = new MethodExtraction(
        source: $source,
        status: ExtractionStatus::Extracted,
        translationApproved: true,
        bindings: [
            new VariableBinding('x', ExpressionType::Integer),
            new VariableBinding('y', ExpressionType::Integer),
        ],
        expression: $matchingExtraction->expression,
    );
    $bindingEvidence = $reporter->translatedObligation($contract, $wrongBindings);
    expect($bindingEvidence->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($bindingEvidence->isSuccessful())->toBeFalse();
    expect($bindingEvidence->details['correspondenceProblem'])->toContain('binding');

    $tooFewBindings = new MethodExtraction(
        source: $source,
        status: ExtractionStatus::Extracted,
        translationApproved: true,
        bindings: [new VariableBinding('a', ExpressionType::Integer)],
        expression: $matchingExtraction->expression,
    );
    $countEvidence = $reporter->translatedObligation($contract, $tooFewBindings);
    expect($countEvidence->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($countEvidence->details['correspondenceProblem'])->toContain('binding(s)');
});

it('reports a changed method body without editing the contract as stale or as a changed sampled result', function (): void {
    $directory = Tools::buildDirectory('contract-evidence-change');
    $file = $directory . '/ChangedSubtraction.php';
    $initial = <<<'PHP'
<?php

declare(strict_types=1);

namespace PestFormalFixture\EvidenceChange;

final class ChangedSubtraction
{
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}
PHP;
    file_put_contents($file, $initial . "\n");
    require_once $file;
    $class = \PestFormalFixture\EvidenceChange\ChangedSubtraction::class;
    $oldSource = MethodSource::resolve($class, 'sub');
    $contract = (new SubtractionModelAdapter())->adapt($oldSource);
    $contractFingerprint = $contract->fingerprint();
    $reporter = new ContractEvidenceReporter();
    $samples = [['a' => 5, 'b' => 3]];

    $before = $reporter->sampledPhpCheck($contract, fn(int $a, int $b): int => $a - $b, $samples);
    expect($before->isSuccessful())->toBeTrue();

    file_put_contents($file, str_replace('return $a - $b;', 'return $a + $b;', $initial) . "\n");
    $newSource = MethodSource::resolve($class, 'sub');
    $change = $newSource->changesFrom($oldSource);
    expect($change->bodyChanged)->toBeTrue();
    expect($change->signatureChanged)->toBeFalse();
    expect($newSource->fingerprint)->not->toBe($oldSource->fingerprint);

    $after = $reporter->sampledPhpCheck($contract, fn(int $a, int $b): int => $a + $b, $samples);
    expect($contract->fingerprint())->toBe($contractFingerprint);
    expect($after->isSuccessful())->toBeFalse();
    expect($after->status)->toBe(VerificationOutcomeStatus::Refuted);
    expect($after->describe())->toContain('Method: ' . $class . '::sub');
    expect($after->describe())->toContain('Contract: ' . $contractFingerprint);
    expect($after->describe())->toContain('Assumptions:');
    expect($after->describe())->toContain('Failure location: ' . $contract->source->span->format());

    $stale = $reporter->sampledPhpCheck($contract, fn(int $a, int $b): int => $a + $b, $samples, currentSource: $newSource);
    expect($stale->status)->toBe(VerificationOutcomeStatus::Unsupported);
    expect($stale->isSuccessful())->toBeFalse();
    expect($stale->details['sourceChange'])->toContain('bodyChanged=yes');
    expect($stale->failureLocation?->file)->toBe($file);
    expect($stale->describe())->toContain('Method source changed since the contract was recorded');
    expect($stale->describe())->toContain('bodyChanged=yes');
    expect($stale->describe())->toContain('Method: ' . $class . '::sub');
    expect($stale->describe())->toContain('Contract: ' . $contractFingerprint);
    expect($stale->describe())->toContain('Assumptions:');

    $documentation = (string) file_get_contents(Tools::root() . '/docs/evidence.md');
    expect($documentation)->toContain('model_proof');
    expect($documentation)->toContain('translated_obligation');
    expect($documentation)->toContain('sampled_php_check');
    expect($documentation)->toContain('experimental');
    expect($documentation)->toContain('body');
    expect($documentation)->toContain('Failure location');
});

it('runs the README attribute contract as it is written there', function (): void {
    $readme = (string) file_get_contents(Tools::root() . '/README.md');
    $section = substr($readme, (int) strpos($readme, '## Contracts in attributes'));
    preg_match_all('/```php\n(.*?)```/s', $section, $blocks);
    [$class, $test] = $blocks[1];

    $directory = Tools::buildDirectory('readme-attribute-contract');
    $file = $directory . '/ReadmeAttributeContract.php';
    $check = str_replace("it('subtracts as its contract says', function () {", 'return function (): void {', $test);
    $check = preg_replace('/\}\);\s*$/', '};', $check);
    file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\nnamespace ReadmeAttributeContract;\n\n{$class}\n{$check}\n");

    $run = require $file;
    expect($run)->toBeInstanceOf(Closure::class);
    $run();

    file_put_contents($file, str_replace(['namespace ReadmeAttributeContract', 'return $a - $b;'], ['namespace ReadmeBrokenContract', 'return $a + $b;'], (string) file_get_contents($file)));
    $broken = require $file;
    expect($broken)->toThrow(ContractCheckFailed::class, 'postcondition');
});

it('reports result-dependent model proofs as unsupported under any result binding name', function (): void {
    $contract = (new MethodContractDiscovery())->discover(SubtractionAttributes::class, 'sub');
    $property = (new PropertyParser())->parse(
        'result-dependent subtraction postcondition with arbitrary result binding',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('b', ExpressionType::Integer),
            new VariableBinding('out', ExpressionType::Integer),
        ],
        fn($a, $b, $out) => 0 <= $b,
        fn($a, $b, $out) => $out === $a - $b,
    );
    $reporter = new ContractEvidenceReporter();

    $verified = $reporter->modelProof($contract, $property, verifiedResultForProperty($property));
    expect($verified->status)->toBe(VerificationOutcomeStatus::Unsupported);
    expect($verified->isSuccessful())->toBeFalse();
    expect($verified->details['correspondenceProblem'])->toBeNull();
    expect($verified->details['resultConstrained'])->toBeTrue();
    expect($verified->details['resultModel'])->toBe('unsupported');

    $failed = $reporter->modelProof($contract, $property, new VerificationResult(
        status: VerificationStatus::ProofFailed,
        module: 'GeneratedObligation',
        declaration: 'PestFormalGenerated.obligation_failed',
        message: 'Lean could not prove the generated obligation.',
    ));
    expect($failed->status)->toBe(VerificationOutcomeStatus::Unknown);
    expect($failed->isSuccessful())->toBeFalse();
    expect($failed->details['resultConstrained'])->toBeTrue();
});

it('evaluates result-call postconditions without invoking the method again for the canonical result', function (): void {
    $contract = (new MethodContractDiscovery())->discover(SubtractionAttributes::class, 'sub');
    $calls = 0;
    $evidence = (new ContractEvidenceReporter())->sampledPhpCheck(
        contract: $contract,
        method: function (int $a, int $b) use (&$calls): int {
            $calls++;

            return $a - $b;
        },
        samples: [
            ['a' => 5, 'b' => 3],
            ['a' => 10, 'b' => 4],
        ],
    );

    expect($evidence->status)->toBe(VerificationOutcomeStatus::Unknown);
    expect($evidence->details['checkedSamples'])->toBe(2);
    expect($evidence->details['passedSamples'])->toBe(2);
    expect($calls)->toBe(2);

    $calls = 0;
    $wrong = (new ContractEvidenceReporter())->sampledPhpCheck(
        contract: $contract,
        method: function (int $a, int $b) use (&$calls): int {
            $calls++;

            return $a + $b;
        },
        samples: [['a' => 5, 'b' => 3]],
    );

    expect($wrong->status)->toBe(VerificationOutcomeStatus::Refuted);
    expect($wrong->details['failure']['kind'])->toBe('postcondition');
    expect($wrong->details['failure']['result'])->toBe('8');
    expect($wrong->details['failure']['clause'])->toBe('($this->sub($a, $b) === ($a - $b))');
    expect($calls)->toBe(1);
});

it('matches a self-call contract with a result binding even when the method has a parameter named result', function (): void {
    $contract = (new MethodContractDiscovery())->discover(\PestFormalFixture\Contracts\ReservedResult::class, 'sub');
    $property = (new PropertyParser())->parse(
        'result parameter with distinct model result binding',
        [
            new VariableBinding('result', ExpressionType::Integer),
            new VariableBinding('out', ExpressionType::Integer),
        ],
        fn($result, $out) => 0 <= $result,
        fn($result, $out) => $out === $result,
    );
    $evidence = (new ContractEvidenceReporter())->modelProof($contract, $property, verifiedResultForProperty($property));

    expect($evidence->details['correspondenceProblem'])->toBeNull();
    expect($evidence->details['resultConstrained'])->toBeTrue();
    expect($evidence->status)->toBe(VerificationOutcomeStatus::Unsupported);
});


it('keeps accepting result-independent properties that carry a result binding and distinguishes a result parameter', function (): void {
    $contract = (new MethodContractDiscovery())->discover(ThrowingSubtractionContract::class, 'sub');
    $property = (new PropertyParser())->parse(
        'result-independent property with unused result binding',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('b', ExpressionType::Integer),
            new VariableBinding('result', ExpressionType::Integer),
        ],
        fn($a, $b, $result) => 0 <= $b,
        fn($a, $b, $result) => 0 <= $b,
    );
    $evidence = (new ContractEvidenceReporter())->modelProof($contract, $property, verifiedResultForProperty($property));
    expect($evidence->status)->toBe(VerificationOutcomeStatus::SpecificationConsistent);
    expect($evidence->details['resultConstrained'])->toBeFalse();

    $resultParameterContract = (new MethodContractDiscovery())->discover(ReservedResult::class, 'sub');
    $calls = 0;
    $sampled = (new ContractEvidenceReporter())->sampledPhpCheck(
        contract: $resultParameterContract,
        method: function (int $result) use (&$calls): int {
            $calls++;

            return $result;
        },
        samples: [['result' => 7]],
    );
    expect($sampled->status)->toBe(VerificationOutcomeStatus::Unknown);
    expect($sampled->details['checkedSamples'])->toBe(1);
    expect($sampled->details['passedSamples'])->toBe(1);
    expect($calls)->toBe(1);
});
