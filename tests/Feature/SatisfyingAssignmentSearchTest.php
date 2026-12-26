<?php

declare(strict_types=1);

use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Property\SatisfyingAssignmentSearch;
use Pest\Formal\Witness\PropertyIdentity;

/**
 * @return array<string, string>
 */
function decimalAssignment(?array $assignment): array
{
    expect($assignment)->not->toBeNull();

    $values = [];

    foreach ($assignment ?? [] as $name => $value) {
        expect($value)->toBeInstanceOf(BigInteger::class);
        $values[(string) $name] = (string) $value;
    }

    return $values;
}

it('finds five positive variables quickly instead of holding early variables at zero', function (): void {
    $bindings = [];

    foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
        $bindings[] = new VariableBinding($name, ExpressionType::Integer);
    }

    $property = (new PropertyParser())->parse(
        'five positive variables',
        $bindings,
        fn($a, $b, $c, $d, $e) => 0 < $a && 0 < $b && 0 < $c && 0 < $d && 0 < $e,
        fn($a, $b, $c, $d, $e) => 0 < $a + $b + $c + $d + $e,
    );
    $search = new SatisfyingAssignmentSearch();

    expect(decimalAssignment($search->find($property, maxAssignments: 10)))->toBe([
        'a' => '1',
        'b' => '1',
        'c' => '1',
        'd' => '1',
        'e' => '1',
    ]);
    expect($search->find($property, maxAssignments: 1))->toBeNull();
    expect($search->find($property, maxAssignments: 0))->toBeNull();
});

it('derives a variable defined by a linear equality from the other variables', function (): void {
    $bindings = [
        new VariableBinding('net', ExpressionType::Integer),
        new VariableBinding('gross', ExpressionType::Integer),
    ];
    $property = (new PropertyParser())->parse(
        'gross defined by net',
        $bindings,
        fn($net, $gross) => 1000 <= $net && $gross === $net + 30 + 7,
        fn($net, $gross) => $net < $gross,
    );
    $search = new SatisfyingAssignmentSearch();

    expect(decimalAssignment($search->find($property, maxAssignments: 20)))->toBe([
        'net' => '1000',
        'gross' => '1037',
    ]);
    expect($search->find($property, maxAssignments: 5))->toBeNull();

    $reversed = (new PropertyParser())->parse(
        'gross defined on the right-hand side',
        $bindings,
        fn($net, $gross) => 1000 <= $net && $net + 30 + 7 === $gross,
        fn($net, $gross) => $net < $gross,
    );

    expect(decimalAssignment($search->find($reversed, maxAssignments: 20)))->toBe([
        'net' => '1000',
        'gross' => '1037',
    ]);
});

it('derives candidate values from bounds propagated through strict inequality chains', function (): void {
    $bindings = [];

    foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
        $bindings[] = new VariableBinding($name, ExpressionType::Integer);
    }

    $property = (new PropertyParser())->parse(
        'strict inequality chain',
        $bindings,
        fn($a, $b, $c, $d, $e)
            => 0 < $a && $a < $b && $b < $c && $c < $d && $d < $e,
        fn($a, $b, $c, $d, $e) => $a < $e,
    );
    $search = new SatisfyingAssignmentSearch();
    $values = decimalAssignment($search->find($property, maxAssignments: 20));
    ksort($values);

    expect($values)->toBe([
        'a' => '1',
        'b' => '2',
        'c' => '3',
        'd' => '4',
        'e' => '5',
    ]);
});

it('derives candidate values from bounds propagated through offset inequalities', function (): void {
    $bindings = [
        new VariableBinding('a', ExpressionType::Integer),
        new VariableBinding('b', ExpressionType::Integer),
        new VariableBinding('c', ExpressionType::Integer),
    ];
    $property = (new PropertyParser())->parse(
        'offset inequality chain',
        $bindings,
        fn($a, $b, $c)
            => 1000 <= $a && $a + 500 <= $b && $b + 500 <= $c,
        fn($a, $b, $c) => $a < $c,
    );
    $search = new SatisfyingAssignmentSearch();
    $values = decimalAssignment($search->find($property, maxAssignments: 20));
    ksort($values);

    expect($values)->toBe([
        'a' => '1000',
        'b' => '1500',
        'c' => '2000',
    ]);
});

it('keeps an unsuccessful bounded search fast and deterministic', function (): void {
    $bindings = [
        new VariableBinding('x', ExpressionType::Integer),
        new VariableBinding('y', ExpressionType::Integer),
    ];
    $property = (new PropertyParser())->parse(
        'unsuccessful bounded search',
        $bindings,
        fn($x, $y)
            => 27 <= $x + $x + $x + $x + $x + $x + $x + $x + $x + $x + $x + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y
            && $x + $x + $x + $x + $x + $x + $x + $x + $x + $x + $x + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y <= 45
            && -10 <= $x + $x + $x + $x + $x + $x + $x - $y - $y - $y - $y - $y - $y - $y - $y - $y
            && $x + $x + $x + $x + $x + $x + $x - $y - $y - $y - $y - $y - $y - $y - $y - $y <= 4,
        fn($x, $y) => true,
    );
    $search = new SatisfyingAssignmentSearch();

    $started = hrtime(true);
    $first = $search->find($property);
    $elapsedSeconds = (hrtime(true) - $started) / 1_000_000_000;

    expect($first)->toBeNull();
    expect($elapsedSeconds)->toBeLessThan(1.5);
    expect($search->find($property, maxAssignments: 20000))->toBeNull();
});

it('rechecks a supplied assignment with DeclaredSemantics before accepting it', function (): void {
    $bindings = [
        new VariableBinding('x', ExpressionType::Integer),
        new VariableBinding('y', ExpressionType::Integer),
    ];
    $property = (new PropertyParser())->parse(
        'supplied Diophantine assignment',
        $bindings,
        fn($x, $y)
            => $x + $x + $x + $x + $x + $x + $x + $x + $x + $x + $x
            + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y === 1000000007,
        fn($x, $y) => true,
    );
    $search = new SatisfyingAssignmentSearch();

    expect($search->find($property))->toBeNull();
    expect($search->find($property->satisfiedBy(['x' => 90909088, 'y' => 3]), maxAssignments: 0))->toBe([
        'x' => 90909088,
        'y' => 3,
    ]);
    expect($search->find($property->satisfiedBy(['x' => 90909088, 'y' => 3]), maxAssignments: 20))->toBe([
        'x' => 90909088,
        'y' => 3,
    ]);
    expect($search->find($property->satisfiedBy(['x' => 0, 'y' => 0]), maxAssignments: 0))->toBeNull();
    expect($search->find($property->satisfiedBy(['x' => 0, 'y' => 0])))->toBeNull();
    expect($search->find($property->satisfiedBy(['x' => 90909088]), maxAssignments: 0))->toBeNull();
    expect($search->find($property->satisfiedBy(['x' => 'not-an-integer', 'y' => 3]), maxAssignments: 0))->toBeNull();
});

it('rejects an invalid supplied assignment without falling back to bounded search (#50)', function (): void {
    $property = (new PropertyParser())->parse(
        'positive x',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => 0 < $x,
        fn($x) => 0 <= $x,
    );
    $search = new SatisfyingAssignmentSearch();

    expect(decimalAssignment($search->find($property)))->toBe(['x' => '1']);

    $invalid = $property->satisfiedBy(['x' => -5]);
    expect($search->find($invalid))->toBeNull();
    expect($search->find($invalid, maxAssignments: 20000))->toBeNull();

    $reason = $search->validateSuppliedAssignment($invalid);
    expect($reason)->toBeString()
        ->toContain("['x' => -5]")
        ->toContain('does not satisfy the assumptions')
        ->toContain('positive x');
    expect($search->validateSuppliedAssignment($property->satisfiedBy(['x' => 1])))->toBeNull();
});

it('reports missing, unknown and mistyped supplied assignment reasons (#50)', function (): void {
    $bindings = [
        new VariableBinding('x', ExpressionType::Integer),
        new VariableBinding('y', ExpressionType::Integer),
    ];
    $property = (new PropertyParser())->parse(
        'two positive variables',
        $bindings,
        fn($x, $y) => 0 < $x && 0 < $y,
        fn($x, $y) => true,
    );
    $search = new SatisfyingAssignmentSearch();

    $missing = $search->validateSuppliedAssignment($property->satisfiedBy(['x' => 1]));
    expect($missing)->toBeString()
        ->toContain("['x' => 1]")
        ->toContain('Missing assignment for variable y.');

    $unknown = $search->validateSuppliedAssignment($property->satisfiedBy(['x' => 1, 'y' => 1, 'z' => 1]));
    expect($unknown)->toBeString()
        ->toContain('Unknown assignment variable: z');

    $wrongInteger = $search->validateSuppliedAssignment(
        $property->satisfiedBy(['x' => 1.5, 'y' => 1]),
    );
    expect($wrongInteger)->toBeString()
        ->toContain("['x' => 1.5, 'y' => 1]")
        ->toContain('Assignment for integer variable x must be an integer or decimal string.');

    $malformedInteger = $search->validateSuppliedAssignment(
        $property->satisfiedBy(['x' => 'not-an-integer', 'y' => 1]),
    );
    expect($malformedInteger)->toBeString()
        ->toContain("['x' => 'not-an-integer', 'y' => 1]")
        ->toContain('Invalid decimal integer: not-an-integer');

    $booleanProperty = (new PropertyParser())->parse(
        'boolean flag',
        [new VariableBinding('flag', ExpressionType::Boolean)],
        fn($flag) => $flag,
        fn($flag) => true,
    );
    $wrongBoolean = $search->validateSuppliedAssignment($booleanProperty->satisfiedBy(['flag' => 'yes']));
    expect($wrongBoolean)->toBeString()
        ->toContain("['flag' => 'yes']")
        ->toContain('Assignment for Boolean variable flag must be a bool.');

    $unnamed = $search->validateSuppliedAssignment($property->satisfiedBy([5]));
    expect($unnamed)->toBeString()
        ->toContain('[5]')
        ->toContain('must be keyed by variable name');
    expect($search->find($property->satisfiedBy([5]), maxAssignments: 20))->toBeNull();

    $mixed = $search->validateSuppliedAssignment($property->satisfiedBy(['x' => 1, 5]));
    expect($mixed)->toBeString()
        ->toContain("['x' => 1, 5]")
        ->toContain('must be keyed by variable name');
});

it('keeps supplied assignments out of the property fingerprint (#50)', function (): void {
    $property = (new PropertyParser())->parse(
        'positive x fingerprint',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => 0 < $x,
        fn($x) => 0 <= $x,
    );

    expect(PropertyIdentity::fromSpecification($property->satisfiedBy(['x' => 1]))->fingerprint)
        ->toBe(PropertyIdentity::fromSpecification($property)->fingerprint);
    expect(PropertyIdentity::fromSpecification($property->satisfiedBy(['x' => -5]))->fingerprint)
        ->toBe(PropertyIdentity::fromSpecification($property)->fingerprint);
});
