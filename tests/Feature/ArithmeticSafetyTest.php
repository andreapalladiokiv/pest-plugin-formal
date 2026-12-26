<?php

declare(strict_types=1);

use Pest\Formal\Arithmetic\ArithmeticBinary;
use Pest\Formal\Arithmetic\ArithmeticLiteral;
use Pest\Formal\Arithmetic\ArithmeticObligationKind;
use Pest\Formal\Arithmetic\ArithmeticOperation;
use Pest\Formal\Arithmetic\ArithmeticSafetyObligationGenerator;
use Pest\Formal\Arithmetic\ArithmeticSafetyReport;
use Pest\Formal\Arithmetic\ArithmeticSafetySpecification;
use Pest\Formal\Arithmetic\ArithmeticSafetyVerifier;
use Pest\Formal\Arithmetic\ArithmeticVariable;
use Pest\Formal\Arithmetic\PhpArithmeticModel;
use Pest\Formal\Contract\ContractRegistry;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Report\ContractCheckFailed;
use Pest\Formal\Report\ContractEvidenceKind;
use Pest\Formal\Report\ContractEvidenceReporter;
use Pest\Formal\Report\ContractReport;
use Pest\Formal\Source\StraightLineMethodExtractor;
use Pest\Formal\Tests\Support\ArithmeticProbeClient;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Verification\VerificationStatus;
use PestFormalFixture\Contracts\NoAttributes;
use PestFormalFixture\Extraction\SideEffectMethod;
use PestFormalFixture\PhpSemantics\AverageCalculation;

require_once __DIR__.'/../../fixtures/contracts/ContractMethods.php';
require_once __DIR__.'/../../fixtures/source-extraction/ExtractionMethods.php';
require_once __DIR__.'/../../fixtures/php-semantics/src/ArithmeticMethods.php';

beforeEach(function (): void {
    ContractRegistry::resetDefault();
});

function averageExpression(): ArithmeticBinary
{
    return new ArithmeticBinary(
        ArithmeticOperation::IntDiv,
        new ArithmeticBinary(
            ArithmeticOperation::Add,
            new ArithmeticVariable('a'),
            new ArithmeticVariable('b'),
        ),
        new ArithmeticLiteral(2),
    );
}

/**
 * @return list<VariableBinding>
 */
function averageBindings(): array
{
    return [
        new VariableBinding('a', ExpressionType::Integer),
        new VariableBinding('b', ExpressionType::Integer),
    ];
}

function safeAverageSpecification(): ArithmeticSafetySpecification
{
    $bindings = averageBindings();
    $parsed = (new PropertyParser)->parse(
        'naive average with safe input bounds',
        $bindings,
        fn ($a, $b) =>
            0 <= $a && $a <= 4611686018427387903
            && 0 <= $b && $b <= 4611686018427387903,
        fn ($a, $b) => true,
    );

    return new ArithmeticSafetySpecification(
        'safe naive average (a + b) intdiv 2',
        $bindings,
        averageExpression(),
        $parsed->assumption,
    );
}

function unsafeAverageSpecification(): ArithmeticSafetySpecification
{
    $bindings = averageBindings();
    $parsed = (new PropertyParser)->parse(
        'naive average with only non-negative inputs',
        $bindings,
        fn ($a, $b) =>
            0 <= $a && 0 <= $b,
        fn ($a, $b) => true,
    );

    return new ArithmeticSafetySpecification(
        'unsafe naive average (a + b) intdiv 2',
        $bindings,
        averageExpression(),
        $parsed->assumption,
    );
}

function safeAverageReport(): ArithmeticSafetyReport
{
    static $report = null;

    if (! $report instanceof ArithmeticSafetyReport) {
        $report = (new ArithmeticSafetyVerifier)->verify(
            safeAverageSpecification(),
            temporaryBaseDirectory: Tools::buildDirectory('arithmetic-safety-safe'),
        );
    }

    return $report;
}

function unsafeAverageReport(): ArithmeticSafetyReport
{
    static $report = null;

    if (! $report instanceof ArithmeticSafetyReport) {
        $report = (new ArithmeticSafetyVerifier)->verify(
            unsafeAverageSpecification(),
            temporaryBaseDirectory: Tools::buildDirectory('arithmetic-safety-unsafe'),
        );
    }

    return $report;
}

it('generates separate deterministic range and divisor obligations for the naive average', function (): void {
    $spec = safeAverageSpecification();
    $generator = new ArithmeticSafetyObligationGenerator;
    $first = $generator->generate($spec);
    $second = $generator->generate($spec);

    expect($first->source)->toBe($second->source);
    expect($first->obligations)->toHaveCount(2);
    expect($first->rangeObligations())->toHaveCount(1);
    expect($first->divisorObligations())->toHaveCount(1);
    expect($first->rangeObligations()[0]->kind)->toBe(ArithmeticObligationKind::Range);
    expect($first->rangeObligations()[0]->path)->toBe('root.left');
    expect($first->rangeObligations()[0]->description)->toContain('($a + $b)');
    expect($first->rangeObligations()[0]->proposition)->toContain('(-9223372036854775808) ≤')
        ->toContain('≤ 9223372036854775807')
        ->toContain('4611686018427387903');
    expect($first->divisorObligations()[0]->kind)->toBe(ArithmeticObligationKind::ValidDivisor);
    expect($first->divisorObligations()[0]->path)->toBe('root');
    expect($first->divisorObligations()[0]->description)->toContain('intdiv(($a + $b), 2)');
    expect($first->divisorObligations()[0]->proposition)->toContain('≠ 0')
        ->toContain('¬ (')
        ->toContain('(-1)');
    expect($first->rangeObligations()[0]->declaration)
        ->not->toBe($first->divisorObligations()[0]->declaration);
    expect($first->expression)->toBe('intdiv(($a + $b), 2)');
    expect($first->hygienicNames)->toBe(['a' => 'v0_a', 'b' => 'v1_b']);
    expect($first->source)->toContain('theorem range_0_')
        ->toContain('theorem divisor_0_')
        ->toContain('omega');
});

it('requires safe preconditions: safe average obligations pass but unbounded sum fails in Lean', function (): void {
    $safe = safeAverageReport();

    expect($safe->isVerified())->toBeTrue($safe->describe());
    expect($safe->rangeResults())->toHaveCount(1);
    expect($safe->divisorResults())->toHaveCount(1);
    expect($safe->rangeResults()[0]->isVerified())->toBeTrue();
    expect($safe->divisorResults()[0]->isVerified())->toBeTrue();
    expect($safe->describe())->toContain('model-only')
        ->toContain('intdiv(($a + $b), 2)')
        ->toContain('Obligations: 2 (range 1, valid divisor 1)');

    $unsafe = unsafeAverageReport();

    expect($unsafe->isVerified())->toBeFalse();
    expect($unsafe->rangeResults())->toHaveCount(1);
    expect($unsafe->rangeResults()[0]->isVerified())->toBeFalse();
    expect($unsafe->divisorResults())->toHaveCount(1);
    expect($unsafe->divisorResults()[0]->isVerified())->toBeTrue();
    expect($unsafe->failedResults())->toHaveCount(1);
    expect($unsafe->failedResults()[0]->obligation->kind)->toBe(ArithmeticObligationKind::Range);
    expect($unsafe->status()->value)->not->toBe('verified');
})->group('lean');

it('demonstrates the naive average can overflow even when its mathematical result fits', function (): void {
    $model = new PhpArithmeticModel;
    $max = BigInteger::fromInt(PHP_INT_MAX);
    $sum = $max->add($max);
    $mathematicalAverage = $sum->truncatedQuotient(BigInteger::fromInt(2));

    expect($sum->toDecimal())->toBe('18446744073709551614');
    expect($mathematicalAverage->toDecimal())->toBe((string) PHP_INT_MAX);
    expect($mathematicalAverage->toInt('average'))->toBe(PHP_INT_MAX);
    expect($model->evaluate(ArithmeticOperation::Add, PHP_INT_MAX, PHP_INT_MAX)->isOverflow())->toBeTrue();

    $observation = ArithmeticProbeClient::run([[
        'operation' => 'add',
        'left' => (string) PHP_INT_MAX,
        'right' => (string) PHP_INT_MAX,
    ]])[0];
    expect($observation['status'])->toBe('value');
    expect($observation['type'])->toBe('float');

    $process = Tools::run([PHP_BINARY, Tools::root().'/fixtures/php-semantics/observe.php'], Tools::root(), 60);
    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
    $observed = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($observed['average_overflow_sum_fits_average']['status'])->toBe('exception');
    expect($observed['average_overflow_sum_fits_average']['class'])->toBe('TypeError');
    expect($observed['average_overflow_sum_fits_average']['message'])->toContain('float given');
});

it('preserves model-only contract evidence when extraction is unavailable or rejected', function (): void {
    $report = safeAverageReport();
    $reporter = new ContractEvidenceReporter;
    $contract = (new MethodContractDiscovery)->discover(NoAttributes::class, 'identity');
    expect($contract->isModelOnly())->toBeTrue();

    $unavailable = $reporter->arithmeticSafety($contract, safeAverageSpecification(), $report);
    expect($unavailable->kind)->toBe(ContractEvidenceKind::ModelProof);
    expect($unavailable->status)->toBe(VerificationOutcomeStatus::Proven);
    expect($unavailable->isSuccessful())->toBeTrue();
    expect($unavailable->experimental)->toBeFalse();
    expect($unavailable->details['modelOnly'])->toBeTrue();
    expect($unavailable->details['sourceExtraction']['available'])->toBeFalse();
    expect($unavailable->details['sourceExtraction']['status'])->toBe('unavailable');
    expect($unavailable->details['rangeObligations'])->toBe(1);
    expect($unavailable->details['validDivisorObligations'])->toBe(1);
    expect($unavailable->assumptions)->toContain('model-only arithmetic safety obligations; no PHP source translation claim (ADR 0001 no_go)');
    expect($unavailable->assumptions)->toContain('arithmetic safety precondition: '.$report->generated->precondition);
    expect($unavailable->describe())->toContain('Evidence: model_proof')
        ->toContain('Method: '.NoAttributes::class.'::identity')
        ->toContain('model-only')
        ->toContain('source extraction unavailable');

    $extraction = (new StraightLineMethodExtractor)->extract(SideEffectMethod::class, 'mutationStatement');
    expect($extraction->isRejected())->toBeTrue();
    $rejected = $reporter->arithmeticSafety($contract, safeAverageSpecification(), $report, extraction: $extraction);
    expect($rejected->isSuccessful())->toBeTrue();
    expect($rejected->details['sourceExtraction']['status'])->toBe('rejected');
    expect($rejected->details['sourceExtraction']['rejectionCode'])->toBe('side_effect');
    expect($rejected->describe())->toContain('source extraction unavailable');

    $failed = $reporter->arithmeticSafety($contract, unsafeAverageSpecification(), unsafeAverageReport());
    expect($failed->isSuccessful())->toBeFalse();
    expect($failed->status)->toBe(VerificationOutcomeStatus::Unknown);
    expect($failed->failureLocation?->file)->toBe($contract->source->file);
    expect($failed->details['obligations'])->toHaveCount(2);
    expect($failed->describe())->toContain('Failure location:');
})->group('lean');

it('reports missing method evidence instead of presenting successful arithmetic safety evidence as a failure (#51)', function (): void {
    $report = safeAverageReport();
    $contract = (new MethodContractDiscovery)->discover(NoAttributes::class, 'identity');
    $evidence = (new ContractEvidenceReporter)->arithmeticSafety($contract, safeAverageSpecification(), $report);

    expect($evidence->status)->toBe(VerificationOutcomeStatus::Proven);
    expect($evidence->isSuccessful())->toBeTrue();
    expect($evidence->details['modelOnly'])->toBeTrue();

    $contractReport = (new ContractReport($contract))->add($evidence);
    expect($contractReport->isSuccessful())->toBeFalse();
    expect($contractReport->firstFailure())->toBeNull();

    try {
        $contractReport->assertPassed();
        $this->fail('Expected an incomplete contract report failure.');
    } catch (ContractCheckFailed $exception) {
        expect($exception->evidence)->toBeNull();
        expect($exception->getMessage())
            ->toContain('no evidence about the method itself')
            ->toContain('sampledPhpCheck()')
            ->not->toContain('Status: proven')
            ->not->toContain('Model-only arithmetic safety obligations verified');
    }
})->group('lean');

it('rejects arithmetic safety reports that do not correspond to the supplied specification', function (): void {
    $report = safeAverageReport();
    $contract = (new MethodContractDiscovery)->discover(NoAttributes::class, 'identity');
    $reporter = new ContractEvidenceReporter;

    $renamed = new ArithmeticSafetySpecification(
        'different arithmetic specification',
        averageBindings(),
        averageExpression(),
        safeAverageSpecification()->precondition,
    );
    $nameMismatch = $reporter->arithmeticSafety($contract, $renamed, $report);
    expect($nameMismatch->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($nameMismatch->isSuccessful())->toBeFalse();
    expect($nameMismatch->details['correspondenceProblem'])->toContain('name');

    $otherExpression = new ArithmeticSafetySpecification(
        $report->specification->name,
        averageBindings(),
        new ArithmeticBinary(
            ArithmeticOperation::Add,
            new ArithmeticVariable('a'),
            new ArithmeticLiteral(7),
        ),
        safeAverageSpecification()->precondition,
    );
    $expressionMismatch = $reporter->arithmeticSafety($contract, $otherExpression, $report);
    expect($expressionMismatch->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($expressionMismatch->isSuccessful())->toBeFalse();
    expect($expressionMismatch->details['correspondenceProblem'])->toContain('expression');

    $otherBindings = new ArithmeticSafetySpecification(
        $report->specification->name,
        [new VariableBinding('b', ExpressionType::Integer), new VariableBinding('a', ExpressionType::Integer)],
        averageExpression(),
        safeAverageSpecification()->precondition,
    );
    $bindingMismatch = $reporter->arithmeticSafety($contract, $otherBindings, $report);
    expect($bindingMismatch->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($bindingMismatch->isSuccessful())->toBeFalse();
    expect($bindingMismatch->details['correspondenceProblem'])->toContain('bindings');

    $otherPrecondition = new ArithmeticSafetySpecification(
        $report->specification->name,
        averageBindings(),
        averageExpression(),
        unsafeAverageSpecification()->precondition,
    );
    $preconditionMismatch = $reporter->arithmeticSafety($contract, $otherPrecondition, $report);
    expect($preconditionMismatch->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($preconditionMismatch->isSuccessful())->toBeFalse();
    expect($preconditionMismatch->details['correspondenceProblem'])->toContain('precondition');

    $specification = safeAverageSpecification();
    $generated = (new ArithmeticSafetyObligationGenerator)->generate($specification);
    $swapped = $reporter->arithmeticSafety(
        $contract,
        $specification,
        new ArithmeticSafetyReport($specification, $generated, array_reverse($report->results)),
    );
    expect($swapped->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($swapped->isSuccessful())->toBeFalse();
    expect($swapped->details['correspondenceProblem'])->toContain('does not match generated obligation');
});

it('rejects invalid arithmetic safety specifications', function (): void {
    $bindings = averageBindings();
    $precondition = safeAverageSpecification()->precondition;

    expect(fn () => new ArithmeticSafetySpecification(
        'unknown variable',
        $bindings,
        new ArithmeticBinary(ArithmeticOperation::Add, new ArithmeticVariable('a'), new ArithmeticVariable('missing')),
        $precondition,
    ))->toThrow(InvalidArgumentException::class, 'unknown variable: missing');

    expect(fn () => new ArithmeticSafetySpecification(
        'boolean arithmetic',
        [new VariableBinding('flag', ExpressionType::Boolean)],
        new ArithmeticVariable('flag'),
        new \Pest\Formal\Expression\BooleanLiteral(true),
    ))->toThrow(InvalidArgumentException::class, 'must have integer type');

    expect(fn () => new ArithmeticSafetySpecification(
        'non-boolean precondition',
        $bindings,
        averageExpression(),
        new \Pest\Formal\Expression\IntegerLiteral(1),
    ))->toThrow(InvalidArgumentException::class, 'must be a Boolean expression');
});

function safeProductSpecification(): ArithmeticSafetySpecification
{
    $bindings = [
        new VariableBinding('a', ExpressionType::Integer),
        new VariableBinding('b', ExpressionType::Integer),
    ];
    $parsed = (new PropertyParser)->parse(
        'bounded multiplication inputs',
        $bindings,
        fn ($a, $b) =>
            0 <= $a && $a <= 1000000000
            && 0 <= $b && $b <= 10000,
        fn ($a, $b) => true,
    );

    return new ArithmeticSafetySpecification(
        'bounded product intdiv(a * b, 10000)',
        $bindings,
        new ArithmeticBinary(
            ArithmeticOperation::IntDiv,
            new ArithmeticBinary(ArithmeticOperation::Multiply, new ArithmeticVariable('a'), new ArithmeticVariable('b')),
            new ArithmeticLiteral(10000),
        ),
        $parsed->assumption,
    );
}

function unboundedProductSpecification(): ArithmeticSafetySpecification
{
    $bindings = [
        new VariableBinding('a', ExpressionType::Integer),
        new VariableBinding('b', ExpressionType::Integer),
    ];
    $parsed = (new PropertyParser)->parse(
        'unbounded multiplication inputs',
        $bindings,
        fn ($a, $b) =>
            0 <= $a && 0 <= $b,
        fn ($a, $b) => true,
    );

    return new ArithmeticSafetySpecification(
        'unbounded product intdiv(a * b, 10000)',
        $bindings,
        new ArithmeticBinary(
            ArithmeticOperation::IntDiv,
            new ArithmeticBinary(ArithmeticOperation::Multiply, new ArithmeticVariable('a'), new ArithmeticVariable('b')),
            new ArithmeticLiteral(10000),
        ),
        $parsed->assumption,
    );
}

function negativeProductSpecification(): ArithmeticSafetySpecification
{
    $bindings = [
        new VariableBinding('a', ExpressionType::Integer),
        new VariableBinding('b', ExpressionType::Integer),
    ];
    $parsed = (new PropertyParser)->parse(
        'negative multiplication inputs',
        $bindings,
        fn ($a, $b) =>
            -10 <= $a && $a <= 10
            && 0 <= $b && $b <= 10,
        fn ($a, $b) => true,
    );

    return new ArithmeticSafetySpecification(
        'negative product intdiv(a * b, 10000)',
        $bindings,
        new ArithmeticBinary(
            ArithmeticOperation::IntDiv,
            new ArithmeticBinary(ArithmeticOperation::Multiply, new ArithmeticVariable('a'), new ArithmeticVariable('b')),
            new ArithmeticLiteral(10000),
        ),
        $parsed->assumption,
    );
}

it('proves bounded non-negative multiplication range obligations and fails closed otherwise', function (): void {
    $generated = (new ArithmeticSafetyObligationGenerator)->generate(safeProductSpecification());
    expect($generated->source)
        ->toContain('Int.mul_le_mul_of_nonneg_right')
        ->toContain('Int.mul_le_mul_of_nonneg_left')
        ->toContain('Int.le_trans')
        ->toContain('omega');

    $safe = (new ArithmeticSafetyVerifier)->verify(
        safeProductSpecification(),
        temporaryBaseDirectory: Tools::buildDirectory('arithmetic-safety-multiply-safe'),
    );
    expect($safe->isVerified())->toBeTrue($safe->describe());
    expect($safe->rangeResults())->toHaveCount(1);
    expect($safe->divisorResults())->toHaveCount(1);

    $unsafe = (new ArithmeticSafetyVerifier)->verify(
        unboundedProductSpecification(),
        temporaryBaseDirectory: Tools::buildDirectory('arithmetic-safety-multiply-unsafe'),
    );
    expect($unsafe->isVerified())->toBeFalse();
    expect($unsafe->rangeResults()[0]->isVerified())->toBeFalse();
    expect($unsafe->divisorResults()[0]->isVerified())->toBeTrue();

    $negative = (new ArithmeticSafetyVerifier)->verify(
        negativeProductSpecification(),
        temporaryBaseDirectory: Tools::buildDirectory('arithmetic-safety-multiply-negative'),
    );
    expect($negative->isVerified())->toBeFalse();
    expect($negative->rangeResults()[0]->isVerified())->toBeFalse();
})->group('lean');

it('reports contradictory arithmetic preconditions as contradictory_assumptions instead of verifying vacuously', function (): void {
    $bindings = [
        new VariableBinding('a', ExpressionType::Integer),
        new VariableBinding('b', ExpressionType::Integer),
    ];
    $precondition = fn ($a, $b) => 0 < $a && $a < 0;
    $parsed = (new PropertyParser)->parse(
        'contradictory arithmetic precondition',
        $bindings,
        $precondition,
        fn ($a, $b) => true,
    );
    $specification = new ArithmeticSafetySpecification(
        'impossible arithmetic safety precondition',
        $bindings,
        new ArithmeticBinary(
            ArithmeticOperation::Multiply,
            new ArithmeticVariable('a'),
            new ArithmeticVariable('b'),
        ),
        $parsed->assumption,
    );

    $report = (new ArithmeticSafetyVerifier)->verify(
        $specification,
        temporaryBaseDirectory: Tools::buildDirectory('arithmetic-safety-contradictory'),
    );

    expect($report->isVerified())->toBeFalse();
    expect($report->status())->toBe(VerificationStatus::ContradictoryAssumptions);
    expect($report->rangeResults())->toHaveCount(1);
    expect($report->rangeResults()[0]->isVerified())->toBeFalse();
    expect($report->describe())->toContain('contradictory_assumptions');
    expect($report->results[0]->verification->message)->toContain('vacuously');

    $contract = (new MethodContractDiscovery)->discover(NoAttributes::class, 'identity');
    $evidence = (new ContractEvidenceReporter)->arithmeticSafety($contract, $specification, $report);

    expect($evidence->isSuccessful())->toBeFalse();
    expect($evidence->status)->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($evidence->status)->not->toBe(VerificationOutcomeStatus::Proven);
    expect($evidence->details['verificationStatus'])->toBe('contradictory_assumptions');
    expect($evidence->details['rangeObligations'])->toBe(1);

    $satisfiable = safeAverageReport();
    expect($satisfiable->isVerified())->toBeTrue($satisfiable->describe());
    expect($satisfiable->status())->toBe(VerificationStatus::Verified);
})->group('lean');
