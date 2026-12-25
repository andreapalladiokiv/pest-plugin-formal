<?php

declare(strict_types=1);

use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Obligation\LeanObligationGenerator;
use Pest\Formal\Proof\ProofDefinition;
use Pest\Formal\Property\PropertyVerifier;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\VerificationStatus;

use function Pest\Formal\integer;

/**
 * @return list<VariableBinding>
 */
function refundPropertyBindings(): array
{
    return [
        new VariableBinding('captured', ExpressionType::Integer),
        new VariableBinding('refunded', ExpressionType::Integer),
        new VariableBinding('amount', ExpressionType::Integer),
    ];
}

it('generates deterministic hygienic Lean obligations matching reviewed fixtures', function (): void {
    $assumption = fn ($captured, $refunded, $amount) =>
        0 <= $refunded && $refunded <= $captured
        && 0 < $amount && $amount <= $captured - $refunded;
    $conclusion = fn ($captured, $refunded, $amount) =>
        $refunded + $amount <= $captured;
    $property = (new PropertyParser)->parse(
        'an accepted refund preserves the captured amount limit',
        refundPropertyBindings(),
        $assumption,
        $conclusion,
    );

    $generator = new LeanObligationGenerator;
    $first = $generator->generate($property);
    $second = $generator->generate($property);

    $root = Tools::root().'/tests/Fixtures/obligations';
    expect($first->proposition)->toBe(trim((string) file_get_contents($root.'/refund-cap.proposition.txt')));
    expect($generator->proposition($property))->toBe($first->proposition);
    expect($first->source)->toBe((string) file_get_contents($root.'/refund-cap.lean'));
    expect($second->source)->toBe($first->source);
    expect($first->hygienicNames)->toBe([
        'captured' => 'v0_captured',
        'refunded' => 'v1_refunded',
        'amount' => 'v2_amount',
    ]);
    expect($generator->contradictionProbe($property)->source)->not->toBe($first->source);
});

it('hygienically renames variables that collide with Lean keywords or generated prefixes', function (): void {
    $bindings = [
        new VariableBinding('omega', ExpressionType::Integer),
        new VariableBinding('Int', ExpressionType::Integer),
        new VariableBinding('v0_omega', ExpressionType::Integer),
        new VariableBinding('and', ExpressionType::Boolean),
    ];
    $assumption = fn ($omega, $Int, $v0_omega, $and) => $omega + $Int <= $v0_omega;
    $conclusion = fn ($omega, $Int, $v0_omega, $and) => $Int + $omega <= $v0_omega;
    $property = (new PropertyParser)->parse('hygiene', $bindings, $assumption, $conclusion);

    $generated = (new LeanObligationGenerator)->generate($property);

    expect(array_values($generated->hygienicNames))->toBe(['v0_omega', 'v1_Int', 'v2_v0_omega', 'v3_and']);
    expect(count(array_unique(array_values($generated->hygienicNames))))->toBe(4);
    expect($generated->declaration)->toMatch('/^PestFormalGenerated\.obligation_[0-9a-f]{16}$/');
});

it('proves the README refund property with omega through the DSL', function (): void {
    $base = Tools::buildDirectory('property-refund');
    $definition = new ProofDefinition('an accepted refund preserves the captured amount limit');
    $definition
        ->in($base)
        ->forAll(
            captured: integer(),
            refunded: integer(),
            amount: integer(),
        )
        ->assuming(
            fn ($captured, $refunded, $amount) =>
                0 <= $refunded && $refunded <= $captured
                && 0 < $amount && $amount <= $captured - $refunded
        )
        ->that(
            fn ($captured, $refunded, $amount) =>
                $refunded + $amount <= $captured
        );

    expect($definition->isProperty())->toBeTrue();
    $result = $definition->verify();

    expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
    expect($result->isVerified())->toBeTrue();
    expect($result->inspection?->kind->value)->toBe('theorem');
    expect($result->inspection?->statementMatches)->toBeTrue();
    expect($result->expectedProposition)->toContain('v0_captured');
})->group('lean');

it('fails verification when the upper bound is removed and never calls it a counterexample', function (): void {
    $assumption = fn ($captured, $refunded, $amount) =>
        0 <= $refunded && $refunded <= $captured && 0 < $amount;
    $conclusion = fn ($captured, $refunded, $amount) =>
        $refunded + $amount <= $captured;
    $property = (new PropertyParser)->parse('missing upper bound', refundPropertyBindings(), $assumption, $conclusion);
    $base = Tools::buildDirectory('property-missing-bound');

    $result = (new PropertyVerifier)->verify($property, temporaryBaseDirectory: $base);

    expect($result->isVerified())->toBeFalse();
    expect($result->status)->toBe(VerificationStatus::ProofFailed);
    expect($result->status->value)->not->toContain('counterexample');
    expect((string) $result->message)->not->toContain('counterexample');
})->group('lean');

it('flags contradictory assumptions in the supported linear fragment', function (): void {
    $bindings = [new VariableBinding('x', ExpressionType::Integer)];
    $assumption = fn ($x) => 0 <= $x && $x < 0;
    $conclusion = fn ($x) => $x < 1;
    $property = (new PropertyParser)->parse('contradictory assumptions', $bindings, $assumption, $conclusion);
    $base = Tools::buildDirectory('property-contradiction');

    $result = (new PropertyVerifier)->verify($property, temporaryBaseDirectory: $base);

    expect($result->isVerified())->toBeFalse();
    expect($result->status)->toBe(VerificationStatus::ContradictoryAssumptions);
    expect($result->message)->toContain('contradictory');
})->group('lean');

it('proves and probes Boolean obligation shapes with simp_all and omega', function (): void {
    $boolBindings = [
        new VariableBinding('a', ExpressionType::Boolean),
        new VariableBinding('b', ExpressionType::Boolean),
    ];
    $base = Tools::buildDirectory('property-boolean-shapes');

    $andImpliesLeft = (new PropertyParser)->parse(
        'a and b implies a',
        $boolBindings,
        fn ($a, $b) => $a && $b,
        fn ($a, $b) => $a,
    );
    $left = (new PropertyVerifier)->verify($andImpliesLeft, temporaryBaseDirectory: $base.'/and-left');
    expect($left->status)->toBe(VerificationStatus::Verified, $left->describe());
    expect($left->isVerified())->toBeTrue();

    $impliesTrue = (new PropertyParser)->parse(
        'a implies true',
        $boolBindings,
        fn ($a, $b) => $a,
        fn ($a, $b) => true,
    );
    $trueResult = (new PropertyVerifier)->verify($impliesTrue, temporaryBaseDirectory: $base.'/implies-true');
    expect($trueResult->status)->toBe(VerificationStatus::Verified, $trueResult->describe());
    expect($trueResult->isVerified())->toBeTrue();

    $falseImpliesA = (new PropertyParser)->parse(
        'false implies a',
        $boolBindings,
        fn ($a, $b) => false,
        fn ($a, $b) => $a,
    );
    $falseResult = (new PropertyVerifier)->verify($falseImpliesA, temporaryBaseDirectory: $base.'/false-implies');
    expect($falseResult->status)->toBe(VerificationStatus::ContradictoryAssumptions);
    expect($falseResult->isVerified())->toBeFalse();

    $andFalseImpliesB = (new PropertyParser)->parse(
        'a and false implies b',
        $boolBindings,
        fn ($a, $b) => $a && false,
        fn ($a, $b) => $b,
    );
    $andFalseResult = (new PropertyVerifier)->verify($andFalseImpliesB, temporaryBaseDirectory: $base.'/and-false');
    expect($andFalseResult->status)->toBe(VerificationStatus::ContradictoryAssumptions);
    expect($andFalseResult->isVerified())->toBeFalse();

    $integerContradiction = (new PropertyParser)->parse(
        'x positive and false is contradictory',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn ($x) => $x > 0 && false,
        fn ($x) => $x > 0,
    );
    $integerResult = (new PropertyVerifier)->verify($integerContradiction, temporaryBaseDirectory: $base.'/integer-false');
    expect($integerResult->status)->toBe(VerificationStatus::ContradictoryAssumptions);
    expect($integerResult->isVerified())->toBeFalse();

    $invalid = (new PropertyParser)->parse(
        'a implies a and b is invalid',
        $boolBindings,
        fn ($a, $b) => $a,
        fn ($a, $b) => $a && $b,
    );
    $invalidResult = (new PropertyVerifier)->verify($invalid, temporaryBaseDirectory: $base.'/invalid');
    expect($invalidResult->status)->toBe(VerificationStatus::ProofFailed);
    expect($invalidResult->isVerified())->toBeFalse();
    expect($invalidResult->status)->not->toBe(VerificationStatus::ContradictoryAssumptions);
})->group('lean');
