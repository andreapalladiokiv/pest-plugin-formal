<?php

declare(strict_types=1);

use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Semantics\DeclaredSemantics;

it('performs exact arbitrary-precision signed integer arithmetic and bounds conversion', function (): void {
    $max = BigInteger::fromInt(PHP_INT_MAX);

    expect($max->add(BigInteger::fromInt(1))->toDecimal())->toBe('9223372036854775808');
    expect(BigInteger::fromInt(PHP_INT_MIN)->subtract(BigInteger::fromInt(1))->toDecimal())->toBe('-9223372036854775809');
    expect(BigInteger::fromDecimal('-9007199254740993')->add(BigInteger::fromDecimal('9007199254740993'))->toDecimal())->toBe('0');
    expect(BigInteger::fromDecimal('999999999999999999999999')->subtract(BigInteger::fromDecimal('1'))->toDecimal())
        ->toBe('999999999999999999999998');
    expect(BigInteger::fromDecimal('-5')->compareTo(BigInteger::fromDecimal('3')))->toBe(-1);
    expect(BigInteger::fromDecimal('-0')->toDecimal())->toBe('0');
    expect(fn () => BigInteger::fromDecimal('12.5'))->toThrow(InvalidArgumentException::class);
    expect(fn () => BigInteger::fromDecimal('01'))->toThrow(InvalidArgumentException::class);
    expect(fn () => BigInteger::fromDecimal('9223372036854775808')->toInt())->toThrow(InvalidArgumentException::class, 'outside the supported 64-bit');
    expect(BigInteger::fromInt(PHP_INT_MIN)->toInt())->toBe(PHP_INT_MIN);
    expect(BigInteger::fromInt(PHP_INT_MAX)->toInt())->toBe(PHP_INT_MAX);
});

it('replays assumptions and conclusions under declared unbounded semantics', function (): void {
    $property = (new PropertyParser)->parse(
        'unbounded subtraction',
        [new VariableBinding('a', ExpressionType::Integer), new VariableBinding('b', ExpressionType::Integer)],
        fn ($a, $b) => 0 <= $b,
        fn ($a, $b) => $a - $b < $a - 2,
    );
    $semantics = new DeclaredSemantics;

    $violation = $semantics->replay($property, ['a' => PHP_INT_MIN, 'b' => 1]);
    expect($violation->assumptionSatisfied)->toBeTrue();
    expect($violation->conclusionSatisfied)->toBeFalse();
    expect($violation->isModelViolation())->toBeTrue();

    $holds = $semantics->replay($property, ['a' => 0, 'b' => 5]);
    expect($holds->conclusionSatisfied)->toBeTrue();
    expect($holds->isModelViolation())->toBeFalse();

    $assumptionFails = $semantics->replay($property, ['a' => 10, 'b' => -1]);
    expect($assumptionFails->assumptionSatisfied)->toBeFalse();
    expect($assumptionFails->isModelViolation())->toBeFalse();

    $rejected = $semantics->tryReplay($property, ['a' => 1]);
    expect($rejected->isModelViolation())->toBeFalse();
    expect($rejected->error)->toContain('Missing assignment for variable b');
    expect($semantics->tryReplay($property, ['a' => 1, 'b' => 2, 'c' => 3])->error)->toContain('Unknown assignment variable');
    expect($semantics->tryReplay($property, ['a' => '1', 'b' => true])->error)->toContain('must be an integer or decimal string');
});
