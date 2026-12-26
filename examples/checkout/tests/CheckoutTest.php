<?php

declare(strict_types=1);

use Example\Checkout\BuggyRoundingSplitter;
use Example\Checkout\CheckoutCalculator;
use Example\Checkout\Coupon;
use Example\Checkout\Currency;
use Example\Checkout\PaymentSplitter;
use Pest\Formal\Arithmetic\ArithmeticBinary;
use Pest\Formal\Arithmetic\ArithmeticLiteral;
use Pest\Formal\Arithmetic\ArithmeticOperation;
use Pest\Formal\Arithmetic\ArithmeticSafetySpecification;
use Pest\Formal\Arithmetic\ArithmeticSafetyVerifier;
use Pest\Formal\Arithmetic\ArithmeticVariable;
use Pest\Formal\Arithmetic\PhpArithmeticModel;
use Pest\Formal\Contract\ContractRegistry;
use Pest\Formal\Counterexample\BoundedCounterexampleSearch;
use Pest\Formal\Counterexample\CounterexampleReplay;
use Pest\Formal\Counterexample\CounterexampleReplayStatus;
use Pest\Formal\Counterexample\MinimizationBudget;
use Pest\Formal\Counterexample\SearchLimits;
use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Source\PhpTargetPlatform;
use Pest\Formal\Witness\ReproducibilityMetadata;
use Pest\Formal\Witness\Witness;
use Symfony\Component\Process\Process;

use function Pest\Formal\contract;
use function Pest\Formal\counterexample;
use function Pest\Formal\integer;
use function Pest\Formal\prove;

beforeEach(function (): void {
    ContractRegistry::resetDefault();
});

function checkoutBaseDirectory(string $name): string
{
    $directory = __DIR__ . '/../build/' . $name;

    if (! is_dir($directory) && ! mkdir($directory, 0o777, true) && ! is_dir($directory)) {
        throw new RuntimeException("Unable to create {$directory}");
    }

    return $directory;
}

function checkoutDiscountExpression(): ArithmeticBinary
{
    return new ArithmeticBinary(
        ArithmeticOperation::IntDiv,
        new ArithmeticBinary(
            ArithmeticOperation::Multiply,
            new ArithmeticVariable('subtotalMinor'),
            new ArithmeticVariable('percentBasisPoints'),
        ),
        new ArithmeticLiteral(10000),
    );
}

function checkoutDecimalBindings(): array
{
    return [
        new VariableBinding('subtotalMinor', ExpressionType::Integer),
        new VariableBinding('percentBasisPoints', ExpressionType::Integer),
    ];
}

function checkoutSafetySpecification(bool $bounded): ArithmeticSafetySpecification
{
    $bindings = checkoutDecimalBindings();
    $assumption = $bounded
        ? (new PropertyParser())->parse(
            'bounded checkout discount inputs',
            $bindings,
            fn($subtotalMinor, $percentBasisPoints)
                => 0 <= $subtotalMinor
                && $subtotalMinor <= 1000000000
                && 0 <= $percentBasisPoints
                && $percentBasisPoints <= 10000,
            fn($subtotalMinor, $percentBasisPoints) => true,
        )->assumption
        : (new PropertyParser())->parse(
            'unbounded checkout discount inputs',
            $bindings,
            fn($subtotalMinor, $percentBasisPoints)
                => 0 <= $subtotalMinor && 0 <= $percentBasisPoints,
            fn($subtotalMinor, $percentBasisPoints) => true,
        )->assumption;

    return new ArithmeticSafetySpecification(
        $bounded ? 'bounded discount intdiv(subtotal * bps, 10000)' : 'unbounded discount intdiv(subtotal * bps, 10000)',
        $bindings,
        checkoutDiscountExpression(),
        $assumption,
    );
}

$splitProperty = require __DIR__ . '/../properties/split.php';
$splitWitness = Witness::fromJson((string) file_get_contents(__DIR__ . '/../witness.json'), $splitProperty);
$buggySplitPredicate = require __DIR__ . '/../predicates/split.php';

$counterexampleReplayCommand = sprintf(
    '%s %s replay --spec=%s --witness=%s --php=%s --budget=200',
    escapeshellarg(PHP_BINARY),
    escapeshellarg(__DIR__ . '/../vendor/bin/pest-formal'),
    escapeshellarg(__DIR__ . '/../properties/split.php'),
    escapeshellarg(__DIR__ . '/../witness.json'),
    escapeshellarg(__DIR__ . '/../predicates/split.php'),
);

counterexample(
    'split rounding witness',
    $splitProperty,
    $splitWitness,
    $buggySplitPredicate,
    new MinimizationBudget(200),
    $counterexampleReplayCommand,
);

prove('discount plus payable reconstructs the subtotal')
    ->forAll(
        subtotal: integer(),
        discount: integer(),
    )
    ->assuming(
        fn($subtotal, $discount)
            => 0 <= $discount && $discount <= $subtotal,
    )
    ->that(
        fn($subtotal, $discount)
            => $discount + ($subtotal - $discount) === $subtotal
            && 0 <= $subtotal - $discount,
    );

prove('a non-negative split keeps both shares bounded')
    ->forAll(
        total: integer(),
        first: integer(),
    )
    ->assuming(
        fn($total, $first)
            => 0 <= $first && $first <= $total,
    )
    ->that(
        fn($total, $first)
            => 0 <= $total - $first && $first <= $total,
    );

it('discovers attributes and pest-declared checkout contracts', function (): void {
    $attributeContract = (new Pest\Formal\Contract\MethodContractDiscovery())
        ->discover(CheckoutCalculator::class, 'discountMinor');
    expect($attributeContract->sources)->toBe([Pest\Formal\Contract\ContractSource::Attribute]);
    expect($attributeContract->requires)->toHaveCount(3);
    expect($attributeContract->ensures)->toHaveCount(2);

    $pestContract = contract(CheckoutCalculator::class, 'payableAfterDiscount')
        ->requires(
            fn($subtotalMinor, $discountMinor)
                => 0 <= $discountMinor && $discountMinor <= $subtotalMinor,
        )
        ->ensures(
            fn($r, $subtotalMinor, $discountMinor)
                => $r === $subtotalMinor - $discountMinor,
        )
        ->discover();

    expect($pestContract->sources)->toBe([Pest\Formal\Contract\ContractSource::Pest]);
    expect($pestContract->requires[0]->format())->toBe('((0 <= $discountMinor) && ($discountMinor <= $subtotalMinor))');
    expect($pestContract->ensures[0]->format())->toBe('($this->payableAfterDiscount($subtotalMinor, $discountMinor) === ($subtotalMinor - $discountMinor))');
});

it('verifies range and divisor safety obligations and exhibits real PHP multiplication overflow', function (): void {
    $safe = (new ArithmeticSafetyVerifier())->verify(
        checkoutSafetySpecification(true),
        temporaryBaseDirectory: checkoutBaseDirectory('arithmetic-safe'),
    );
    expect($safe->isVerified())->toBeTrue($safe->describe());
    expect($safe->rangeResults())->toHaveCount(1);
    expect($safe->divisorResults())->toHaveCount(1);
    expect($safe->describe())->toContain('model-only')
        ->toContain('intdiv(($subtotalMinor * $percentBasisPoints), 10000)');

    $unsafe = (new ArithmeticSafetyVerifier())->verify(
        checkoutSafetySpecification(false),
        temporaryBaseDirectory: checkoutBaseDirectory('arithmetic-unsafe'),
    );
    expect($unsafe->isVerified())->toBeFalse();
    expect($unsafe->rangeResults()[0]->isVerified())->toBeFalse();
    expect($unsafe->divisorResults()[0]->isVerified())->toBeTrue();
    expect($unsafe->status()->value)->not->toBe('verified');

    $model = new PhpArithmeticModel();
    expect($model->evaluate(ArithmeticOperation::Multiply, PHP_INT_MAX, 10000)->isOverflow())->toBeTrue();

    $calculator = new CheckoutCalculator();
    expect($calculator->discountMinor(1_000_000_000, 10000))->toBe(1_000_000_000);
    expect(fn() => $calculator->discountMinor(PHP_INT_MAX, 10000))->toThrow(TypeError::class);
});

it('finds, replays and minimizes the buggy splitter counterexample and tests declared semantics in PHP', function (): void {
    $property = require __DIR__ . '/../properties/split.php';
    $limits = new SearchLimits(integerMin: 0, integerMax: 4, maxAssignments: 1000);
    $search = (new BoundedCounterexampleSearch())->search($property, $limits);

    expect($search->isRefuted())->toBeTrue();
    expect($search->isProven())->toBeFalse();
    expect($search->examined)->toBe(26);
    expect($search->witness()?->values())->toBe(['total' => 1, 'first' => 0, 'second' => 0]);

    $witness = $search->witness();
    $buggyPredicate = require __DIR__ . '/../predicates/split.php';
    $correctPredicate = require __DIR__ . '/../predicates/correct-split.php';
    $replay = new CounterexampleReplay();

    $buggy = $replay->replay($property, $witness, $buggyPredicate, new MinimizationBudget(200), 'replay-test');
    expect($buggy->status)->toBe(CounterexampleReplayStatus::Refuted);
    expect($buggy->isRefuted())->toBeTrue();
    expect($buggy->minimizedWitness->values())->toBe(['total' => 1, 'first' => 0, 'second' => 0]);
    expect($buggy->replayReport?->classification->value)->toBe('model_violation');

    $correct = $replay->replay($property, $witness, $correctPredicate, new MinimizationBudget(200), 'replay-correct');
    expect($correct->status)->toBe(CounterexampleReplayStatus::PhpDivergence);
    expect($correct->isRefuted())->toBeFalse();
    expect($correct->replayReport?->phpValue)->toBeTrue();

    $secondWitness = Witness::forProperty(
        $property,
        ['total' => 3, 'first' => 1, 'second' => 1],
        new ReproducibilityMetadata('checkout-test', PhpTargetPlatform::TARGET),
    );
    $secondBuggy = $replay->replay($property, $secondWitness, $buggyPredicate, new MinimizationBudget(200), 'replay-second-buggy', minimize: false);
    expect($secondBuggy->status)->toBe(CounterexampleReplayStatus::Refuted);
    expect($secondBuggy->minimizedWitness->values())->toBe(['total' => 3, 'first' => 1, 'second' => 1]);
    expect($secondBuggy->replayReport?->phpValue)->toBeFalse();

    $secondCorrect = $replay->replay($property, $secondWitness, $correctPredicate, new MinimizationBudget(200), 'replay-second-correct', minimize: false);
    expect($secondCorrect->status)->toBe(CounterexampleReplayStatus::PhpDivergence);
    expect($secondCorrect->isRefuted())->toBeFalse();
    expect($secondCorrect->replayReport?->phpValue)->toBeTrue();

    $ambiguous = Witness::forProperty(
        $property,
        ['total' => 2, 'first' => 1, 'second' => 0],
        new ReproducibilityMetadata('checkout-test', PhpTargetPlatform::TARGET),
    );
    $ambiguousReplay = $replay->replay($property, $ambiguous, $buggyPredicate, new MinimizationBudget(200), 'replay-ambiguous');
    expect($ambiguousReplay->status)->toBe(CounterexampleReplayStatus::ModelFailure);
    expect($ambiguousReplay->replayReport?->phpValue)->toBeNull();

    expect($buggyPredicate(3, 1, 1))->toBeFalse();
    expect($buggyPredicate(2, 1, 0))->toBeTrue();
    expect($correctPredicate(1, 1, 0))->toBeTrue();
    expect($correctPredicate(1, 0, 0))->toBeTrue();
    expect($correctPredicate(3, 1, 1))->toBeTrue();

    foreach (range(0, 12) as $total) {
        [$first, $second] = (new PaymentSplitter())->split($total);
        expect($first)->toBeGreaterThanOrEqual(0);
        expect($second)->toBeGreaterThanOrEqual(0);
        expect($first + $second)->toBe($total);
        expect(abs($first - $second))->toBeLessThanOrEqual(1);
    }

    foreach ([1, 3, 5, 7] as $oddTotal) {
        [$first, $second] = (new BuggyRoundingSplitter())->split($oddTotal);
        expect($first + $second)->toBe($oddTotal - 1);
    }

    $quote = (new CheckoutCalculator())->quote(
        subtotalMinor: 10000,
        coupon: new Coupon('SAVE15', 1500),
        taxBasisPoints: 825,
        currency: Currency::USD,
    );
    expect($quote->subtotalMinor)->toBe(10000);
    expect($quote->discountMinor)->toBe(1500);
    expect($quote->taxMinor)->toBe(701);
    expect($quote->totalMinor)->toBe(9201);
    expect($quote->currency)->toBe(Currency::USD);

    $process = new Process([
        PHP_BINARY,
        __DIR__ . '/../vendor/bin/pest-formal',
        'replay',
        '--spec=' . __DIR__ . '/../properties/split.php',
        '--witness=' . __DIR__ . '/../witness.json',
        '--php=' . __DIR__ . '/../predicates/split.php',
        '--budget=200',
    ], __DIR__ . '/..');
    $process->run();
    $output = $process->getOutput() . $process->getErrorOutput();
    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('Status: refuted');
    expect($output)->toContain('Minimized: {"total":1,"first":0,"second":0}');
    expect($output)->toContain('Replay classification: model_violation');
    expect($output)->toContain('Replay: ');
});
