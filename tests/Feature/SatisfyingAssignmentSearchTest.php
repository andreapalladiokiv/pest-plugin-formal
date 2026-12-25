<?php

declare(strict_types=1);

use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Property\SatisfyingAssignmentSearch;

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

    $property = (new PropertyParser)->parse(
        'five positive variables',
        $bindings,
        fn ($a, $b, $c, $d, $e) => 0 < $a && 0 < $b && 0 < $c && 0 < $d && 0 < $e,
        fn ($a, $b, $c, $d, $e) => 0 < $a + $b + $c + $d + $e,
    );
    $search = new SatisfyingAssignmentSearch;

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
    $property = (new PropertyParser)->parse(
        'gross defined by net',
        $bindings,
        fn ($net, $gross) => 1000 <= $net && $gross === $net + 30 + 7,
        fn ($net, $gross) => $net < $gross,
    );
    $search = new SatisfyingAssignmentSearch;

    expect(decimalAssignment($search->find($property, maxAssignments: 20)))->toBe([
        'net' => '1000',
        'gross' => '1037',
    ]);
    expect($search->find($property, maxAssignments: 5))->toBeNull();

    $reversed = (new PropertyParser)->parse(
        'gross defined on the right-hand side',
        $bindings,
        fn ($net, $gross) => 1000 <= $net && $net + 30 + 7 === $gross,
        fn ($net, $gross) => $net < $gross,
    );

    expect(decimalAssignment($search->find($reversed, maxAssignments: 20)))->toBe([
        'net' => '1000',
        'gross' => '1037',
    ]);
});

it('rechecks a supplied assignment with DeclaredSemantics before accepting it', function (): void {
    $bindings = [
        new VariableBinding('x', ExpressionType::Integer),
        new VariableBinding('y', ExpressionType::Integer),
    ];
    $property = (new PropertyParser)->parse(
        'supplied Diophantine assignment',
        $bindings,
        fn ($x, $y) =>
            $x + $x + $x + $x + $x + $x + $x + $x + $x + $x + $x
            + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y + $y === 1000000007,
        fn ($x, $y) => true,
    );
    $search = new SatisfyingAssignmentSearch;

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
