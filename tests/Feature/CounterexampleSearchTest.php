<?php

declare(strict_types=1);

use Pest\Formal\Counterexample\BoundedCounterexampleSearch;
use Pest\Formal\Counterexample\SearchLimits;
use Pest\Formal\Counterexample\Z3CounterexampleSearch;
use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Source\PhpTargetPlatform;
use Pest\Formal\Smt\Z3Solver;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Witness\Witness;

function offByOneProperty(): PropertySpecification
{
    return (new PropertyParser())->parse(
        'missing upper bound off by one',
        [
            new VariableBinding('captured', ExpressionType::Integer),
            new VariableBinding('refunded', ExpressionType::Integer),
            new VariableBinding('amount', ExpressionType::Integer),
        ],
        fn($captured, $refunded, $amount) => 0 <= $refunded && $refunded <= $captured && 0 < $amount,
        fn($captured, $refunded, $amount) => $refunded + $amount <= $captured,
    );
}

function tautologyProperty(): PropertySpecification
{
    return (new PropertyParser())->parse(
        'always holds',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => 0 <= $x,
        fn($x) => 0 <= $x,
    );
}

function counterexampleFakeSolver(string $name, string $body): string
{
    $directory = Tools::buildDirectory('counterexample-fakes-' . $name);
    $path = $directory . '/' . $name;
    file_put_contents($path, "#!/bin/sh\n{$body}\n");
    chmod($path, 0o755);

    return $path;
}

it('finds the known off-by-one witness deterministically with explicit limits', function (): void {
    $property = offByOneProperty();
    $limits = new SearchLimits(integerMin: 0, integerMax: 2, maxAssignments: 1000);
    $search = new BoundedCounterexampleSearch();

    $first = $search->search($property, $limits);
    $second = $search->search($property, $limits);

    expect($limits->integerMin)->toBe(0);
    expect($limits->integerMax)->toBe(2);
    expect($limits->maxAssignments)->toBe(1000);
    expect($limits->describe())->toContain('integers 0..2')->toContain('maxAssignments=1000');

    expect($first->status())->toBe(VerificationOutcomeStatus::Refuted);
    expect($first->isRefuted())->toBeTrue();
    expect($first->isProven())->toBeFalse();
    expect($first->examined)->toBe(2);
    expect($first->boundsExhausted)->toBeFalse();
    expect($first->budgetExhausted)->toBeFalse();
    expect($first->stopReason)->toBe('violation');

    $witness = $first->witness();
    expect($witness)->not->toBeNull();
    expect($witness->values())->toBe(['captured' => 0, 'refunded' => 0, 'amount' => 1]);
    expect($witness->property->fingerprint)->toBe($first->outcome->property?->fingerprint);
    expect($witness->reproducibility->generator)->toBe(BoundedCounterexampleSearch::GENERATOR);
    expect($witness->reproducibility->targetPlatform)->toBe(PhpTargetPlatform::TARGET);
    expect($witness->reproducibility->options)->toBe([
        'integerMin' => 0,
        'integerMax' => 2,
        'maxAssignments' => 1000,
    ]);
    expect($witness->isFreshFor($property))->toBeTrue();
    expect(Witness::fromJson($witness->toJson(), $property)->values())->toBe($witness->values());

    expect($second->toArray())->toBe($first->toArray());
    expect($second->witness()?->toJson())->toBe($witness->toJson());
    expect($first->toArray()['examined'])->toBe(2);
});

it('reports exhausted bounds and budgets as unknown, never proven', function (): void {
    $property = tautologyProperty();
    $search = new BoundedCounterexampleSearch();

    $exhausted = $search->search($property, new SearchLimits(integerMin: 0, integerMax: 3, maxAssignments: 100));
    expect($exhausted->status())->toBe(VerificationOutcomeStatus::Unknown);
    expect($exhausted->isProven())->toBeFalse();
    expect($exhausted->isRefuted())->toBeFalse();
    expect($exhausted->witness())->toBeNull();
    expect($exhausted->examined)->toBe(4);
    expect($exhausted->boundsExhausted)->toBeTrue();
    expect($exhausted->budgetExhausted)->toBeFalse();
    expect($exhausted->stopReason)->toBe('bounds_exhausted');
    expect($exhausted->outcome->message)->toContain('finite search is not a proof');

    $budget = $search->search($property, new SearchLimits(integerMin: 0, integerMax: 10, maxAssignments: 3));
    expect($budget->status())->toBe(VerificationOutcomeStatus::Unknown);
    expect($budget->isProven())->toBeFalse();
    expect($budget->isRefuted())->toBeFalse();
    expect($budget->witness())->toBeNull();
    expect($budget->examined)->toBe(3);
    expect($budget->boundsExhausted)->toBeFalse();
    expect($budget->budgetExhausted)->toBeTrue();
    expect($budget->stopReason)->toBe('budget_exhausted');
    expect($budget->outcome->message)->toContain('maxAssignments budget');

    expect(fn() => new SearchLimits(integerMin: 5, integerMax: 1))->toThrow(InvalidArgumentException::class, 'integerMin');
    expect(fn() => new SearchLimits(maxAssignments: 0))->toThrow(InvalidArgumentException::class, 'maxAssignments');
    expect(fn() => new SearchLimits(timeoutSeconds: 0.0))->toThrow(InvalidArgumentException::class, 'timeoutSeconds');
});

it('returns timeout and invalid_specification without claiming proof or refutation', function (): void {
    $search = new BoundedCounterexampleSearch();
    $started = microtime(true);
    $timeout = $search->search(
        tautologyProperty(),
        new SearchLimits(integerMin: -1_000_000, integerMax: 1_000_000, maxAssignments: 1_000_000_000, timeoutSeconds: 0.000001),
    );
    $elapsed = microtime(true) - $started;

    expect($timeout->status())->toBe(VerificationOutcomeStatus::Timeout);
    expect($timeout->isProven())->toBeFalse();
    expect($timeout->isRefuted())->toBeFalse();
    expect($timeout->witness())->toBeNull();
    expect($timeout->stopReason)->toBe('timeout');
    expect($elapsed)->toBeLessThan(2.0);

    $invalid = new PropertySpecification(
        'invalid conclusion type',
        [new VariableBinding('x', ExpressionType::Integer)],
        new BooleanLiteral(true),
        new IntegerLiteral(1),
    );
    $result = $search->search($invalid, new SearchLimits());

    expect($result->status())->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($result->isProven())->toBeFalse();
    expect($result->isRefuted())->toBeFalse();
    expect($result->outcome->message)->toContain('must be Boolean');
});

it('maps optional Z3 search to outcomes and witnesses without treating unsat as proof', function (): void {
    $solver = new Z3Solver();

    if ($solver->resolveBinary() === null || $solver->version() !== Z3Solver::PINNED_VERSION) {
        $this->markTestSkipped('Pinned Z3 ' . Z3Solver::PINNED_VERSION . ' is not installed; set FORMAL_Z3_BINARY or add pinned z3 to PATH.');
    }

    $search = new Z3CounterexampleSearch($solver);
    $falseProperty = (new PropertyParser())->parse(
        'off by one',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => 0 <= $x && $x <= 3,
        fn($x) => $x < 3,
    );
    $refuted = $search->search($falseProperty, 5.0);

    expect($refuted->status())->toBe(VerificationOutcomeStatus::Refuted);
    expect($refuted->isRefuted())->toBeTrue();
    expect($refuted->isProven())->toBeFalse();
    expect($refuted->solverVersion)->toBe('4.13.4');
    expect($refuted->witness()?->values())->toBe(['x' => 3]);
    expect($refuted->witness()?->reproducibility->generator)->toBe(Z3CounterexampleSearch::GENERATOR);
    expect($refuted->witness()?->reproducibility->solverVersion)->toBe('4.13.4');
    expect($refuted->witness()?->isFreshFor($falseProperty))->toBeTrue();

    $trueProperty = (new PropertyParser())->parse(
        'true property',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => 0 <= $x && $x <= 10,
        fn($x) => $x <= 10,
    );
    $noCounterexample = $search->search($trueProperty, 5.0);
    expect($noCounterexample->status())->toBe(VerificationOutcomeStatus::Unknown);
    expect($noCounterexample->isProven())->toBeFalse();
    expect($noCounterexample->isRefuted())->toBeFalse();
    expect($noCounterexample->witness())->toBeNull();
    expect($noCounterexample->stopReason)->toBe('no_counterexample');

    $contradictory = (new PropertyParser())->parse(
        'contradictory',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => $x < 0 && 0 <= $x,
        fn($x) => $x === 0,
    );
    $contradiction = $search->search($contradictory, 5.0);
    expect($contradiction->status())->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($contradiction->isProven())->toBeFalse();
    expect($contradiction->isRefuted())->toBeFalse();
});

it('never turns unavailable or timed-out solvers into proof or refutation', function (): void {
    $falseProperty = (new PropertyParser())->parse(
        'off by one',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => 0 <= $x && $x <= 3,
        fn($x) => $x < 3,
    );

    $unavailable = (new Z3CounterexampleSearch(new Z3Solver(binary: '/nonexistent/pest-formal/z3')))
        ->search($falseProperty, 1.0);
    expect($unavailable->status())->toBe(VerificationOutcomeStatus::Unsupported);
    expect($unavailable->isProven())->toBeFalse();
    expect($unavailable->isRefuted())->toBeFalse();
    expect($unavailable->witness())->toBeNull();
    expect($unavailable->stopReason)->toBe('unavailable');

    $hanging = counterexampleFakeSolver('fake-hang', <<<'SH'
if [ "$1" = "--version" ]; then echo "Z3 version 4.13.4 - 64 bit"; exit 0; fi
sleep 5
SH);
    $timeout = (new Z3CounterexampleSearch(new Z3Solver(binary: $hanging, timeoutSeconds: 0.2)))
        ->search($falseProperty, 0.2);
    expect($timeout->status())->toBe(VerificationOutcomeStatus::Timeout);
    expect($timeout->isProven())->toBeFalse();
    expect($timeout->isRefuted())->toBeFalse();
    expect($timeout->witness())->toBeNull();
    expect($timeout->stopReason)->toBe('timeout');

    $badModel = counterexampleFakeSolver('fake-model', <<<'SH'
if [ "$1" = "--version" ]; then echo "Z3 version 4.13.4 - 64 bit"; exit 0; fi
if grep -q 'get-value' "$1"; then
  printf 'sat\n((v0_x 0))\n'
else
  printf 'sat\n(:reason-unknown "")\nsat\n(:reason-unknown "")\n'
fi
SH);
    $modelFailure = (new Z3CounterexampleSearch(new Z3Solver(binary: $badModel)))
        ->search($falseProperty, 1.0);
    expect($modelFailure->status())->toBe(VerificationOutcomeStatus::Unknown);
    expect($modelFailure->isProven())->toBeFalse();
    expect($modelFailure->isRefuted())->toBeFalse();
    expect($modelFailure->witness())->toBeNull();
    expect($modelFailure->stopReason)->toBe('model_failure');

    expect(fn() => new Pest\Formal\Counterexample\SearchResult(
        Pest\Formal\Verification\VerificationOutcome::proven(Pest\Formal\Witness\PropertyIdentity::fromSpecification($falseProperty)),
        'fake',
    ))->toThrow(InvalidArgumentException::class, 'never be reported as proven');
});

it('enumerates actual enum cases in bounded search and produces replayable enum witnesses', function (): void {
    require_once __DIR__ . '/../../fixtures/domain/PaymentState.php';
    require_once __DIR__ . '/../../fixtures/domain/EmptyState.php';

    $property = (new PropertyParser())->parse(
        'pending is not pending',
        [Pest\Formal\Dsl\VariableDeclaration::finiteEnum(PestFormalFixture\Domain\PaymentState::class)->bind('state')],
        fn($state) => true,
        fn($state) => $state !== PestFormalFixture\Domain\PaymentState::Pending,
    );
    $result = (new BoundedCounterexampleSearch())->search(
        $property,
        new SearchLimits(integerMin: 100, integerMax: 100, maxAssignments: 10),
    );

    expect($result->status())->toBe(VerificationOutcomeStatus::Refuted);
    expect($result->examined)->toBe(1);
    expect($result->stopReason)->toBe('violation');
    expect($result->witness()?->values())->toBe(['state' => PestFormalFixture\Domain\PaymentState::Pending]);
    expect($result->witness()?->toJson())->toContain('"type":"enum"');

    $roundTripped = Pest\Formal\Witness\Witness::fromJson($result->witness()?->toJson() ?? '', $property);
    expect($roundTripped->values())->toBe(['state' => PestFormalFixture\Domain\PaymentState::Pending]);
    $replay = (new Pest\Formal\Replay\PhpReplay())->replay(
        $property,
        $roundTripped->values(),
        fn(PestFormalFixture\Domain\PaymentState $state): bool => $state !== PestFormalFixture\Domain\PaymentState::Pending,
    );
    expect($replay->classification)->toBe(Pest\Formal\Replay\ReplayClassification::ModelViolation);

    $tautology = (new PropertyParser())->parse(
        'enum tautology',
        [Pest\Formal\Dsl\VariableDeclaration::finiteEnum(PestFormalFixture\Domain\PaymentState::class)->bind('state')],
        fn($state) => true,
        fn($state) => true,
    );
    $exhausted = (new BoundedCounterexampleSearch())->search(
        $tautology,
        new SearchLimits(integerMin: 0, integerMax: 1_000_000, maxAssignments: 100),
    );
    expect($exhausted->status())->toBe(VerificationOutcomeStatus::Unknown);
    expect($exhausted->examined)->toBe(4);
    expect($exhausted->boundsExhausted)->toBeTrue();
    expect($exhausted->budgetExhausted)->toBeFalse();
    expect($exhausted->stopReason)->toBe('bounds_exhausted');

    $emptyProperty = (new PropertyParser())->parse(
        'empty enum search',
        [Pest\Formal\Dsl\VariableDeclaration::finiteEnum(PestFormalFixture\Domain\EmptyState::class)->bind('state')],
        fn($state) => true,
        fn($state) => false,
    );
    $empty = (new BoundedCounterexampleSearch())->search($emptyProperty, new SearchLimits(maxAssignments: 10));
    expect($empty->status())->toBe(VerificationOutcomeStatus::InvalidSpecification);
    expect($empty->stopReason)->toBe('invalid_specification');
    expect($empty->examined)->toBe(0);
    expect($empty->outcome->message)->toContain('EmptyState')
        ->toContain('has no cases');
});
