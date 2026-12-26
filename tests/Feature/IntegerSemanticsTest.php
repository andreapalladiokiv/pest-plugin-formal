<?php

declare(strict_types=1);

use Pest\Formal\Arithmetic\ArithmeticOperation;
use Pest\Formal\Arithmetic\PhpArithmeticModel;
use Pest\Formal\Arithmetic\PhpArithmeticOutcome;
use Pest\Formal\Arithmetic\ArithmeticOutcomeKind;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Source\PhpTargetPlatform;
use Pest\Formal\Tests\Support\ArithmeticProbeClient;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationStatus;

/**
 * @return list<array{operation: string, left: string, right: string}>
 */
function integerBoundaryCases(): array
{
    $min = (string) PHP_INT_MIN;
    $max = (string) PHP_INT_MAX;

    return [
        ['operation' => 'add', 'left' => '7', 'right' => '3'],
        ['operation' => 'add', 'left' => $max, 'right' => '0'],
        ['operation' => 'add', 'left' => $max, 'right' => '1'],
        ['operation' => 'add', 'left' => $min, 'right' => '0'],
        ['operation' => 'add', 'left' => $min, 'right' => '-1'],
        ['operation' => 'add', 'left' => '-5', 'right' => '-7'],
        ['operation' => 'subtract', 'left' => '7', 'right' => '3'],
        ['operation' => 'subtract', 'left' => $max, 'right' => '0'],
        ['operation' => 'subtract', 'left' => $max, 'right' => '-1'],
        ['operation' => 'subtract', 'left' => $min, 'right' => '0'],
        ['operation' => 'subtract', 'left' => $min, 'right' => '1'],
        ['operation' => 'subtract', 'left' => $min, 'right' => $min],
        ['operation' => 'multiply', 'left' => '6', 'right' => '7'],
        ['operation' => 'multiply', 'left' => $max, 'right' => '0'],
        ['operation' => 'multiply', 'left' => $min, 'right' => '1'],
        ['operation' => 'multiply', 'left' => $min, 'right' => '-1'],
        ['operation' => 'multiply', 'left' => $max, 'right' => '2'],
        ['operation' => 'multiply', 'left' => '-3', 'right' => '4'],
        ['operation' => 'intdiv', 'left' => '7', 'right' => '2'],
        ['operation' => 'intdiv', 'left' => '-7', 'right' => '2'],
        ['operation' => 'intdiv', 'left' => '7', 'right' => '-2'],
        ['operation' => 'intdiv', 'left' => '-7', 'right' => '-2'],
        ['operation' => 'intdiv', 'left' => $min, 'right' => '1'],
        ['operation' => 'intdiv', 'left' => $min, 'right' => $min],
        ['operation' => 'intdiv', 'left' => $min, 'right' => '-1'],
        ['operation' => 'intdiv', 'left' => $max, 'right' => '-1'],
        ['operation' => 'intdiv', 'left' => '1', 'right' => '0'],
        ['operation' => 'intdiv', 'left' => $min, 'right' => '0'],
        ['operation' => 'intdiv', 'left' => '0', 'right' => '0'],
    ];
}

it('models explicit overflow and exception outcomes separately from mathematical integers', function (): void {
    $model = new PhpArithmeticModel();
    $model->assertRuntimeMatchesTarget();

    expect($model->platform->describe())->toContain('PHP 8.4')->toContain('64-bit');
    expect($model->evaluate(ArithmeticOperation::Add, 7, 3))->toEqual(PhpArithmeticOutcome::value(10));
    expect($model->evaluate(ArithmeticOperation::Add, PHP_INT_MAX, 1))->toEqual(PhpArithmeticOutcome::overflow());
    expect($model->evaluate(ArithmeticOperation::Add, PHP_INT_MIN, -1))->toEqual(PhpArithmeticOutcome::overflow());
    expect($model->evaluate(ArithmeticOperation::Add, PHP_INT_MIN, 0))->toEqual(PhpArithmeticOutcome::value(PHP_INT_MIN));
    expect($model->evaluate(ArithmeticOperation::Add, PHP_INT_MAX, 0))->toEqual(PhpArithmeticOutcome::value(PHP_INT_MAX));

    expect($model->evaluate(ArithmeticOperation::Subtract, PHP_INT_MIN, 1))->toEqual(PhpArithmeticOutcome::overflow());
    expect($model->evaluate(ArithmeticOperation::Subtract, PHP_INT_MAX, -1))->toEqual(PhpArithmeticOutcome::overflow());
    expect($model->evaluate(ArithmeticOperation::Subtract, PHP_INT_MIN, PHP_INT_MIN))->toEqual(PhpArithmeticOutcome::value(0));

    expect($model->evaluate(ArithmeticOperation::Multiply, PHP_INT_MIN, -1))->toEqual(PhpArithmeticOutcome::overflow());
    expect($model->evaluate(ArithmeticOperation::Multiply, PHP_INT_MAX, 2))->toEqual(PhpArithmeticOutcome::overflow());
    expect($model->evaluate(ArithmeticOperation::Multiply, PHP_INT_MIN, 1))->toEqual(PhpArithmeticOutcome::value(PHP_INT_MIN));
    expect($model->evaluate(ArithmeticOperation::Multiply, 0, PHP_INT_MAX))->toEqual(PhpArithmeticOutcome::value(0));

    expect($model->evaluate(ArithmeticOperation::IntDiv, PHP_INT_MIN, -1))->toEqual(PhpArithmeticOutcome::arithmeticError());
    expect($model->evaluate(ArithmeticOperation::IntDiv, 1, 0))->toEqual(PhpArithmeticOutcome::divisionByZero());
    expect($model->evaluate(ArithmeticOperation::IntDiv, PHP_INT_MIN, 0))->toEqual(PhpArithmeticOutcome::divisionByZero());
    expect($model->evaluate(ArithmeticOperation::IntDiv, PHP_INT_MAX, -1))->toEqual(PhpArithmeticOutcome::value(-PHP_INT_MAX));
    expect($model->evaluate(ArithmeticOperation::IntDiv, -7, 2))->toEqual(PhpArithmeticOutcome::value(-3));
    expect($model->evaluate(ArithmeticOperation::IntDiv, 7, -2))->toEqual(PhpArithmeticOutcome::value(-3));
    expect($model->evaluate(ArithmeticOperation::IntDiv, -7, -2))->toEqual(PhpArithmeticOutcome::value(3));

    expect(PhpArithmeticOutcome::overflow()->expectedRuntimeType())->toBe('float');
    expect(PhpArithmeticOutcome::value(1)->expectedRuntimeType())->toBe('int');
    expect(PhpArithmeticOutcome::arithmeticError()->exceptionClass())->toBe('ArithmeticError');
    expect(PhpArithmeticOutcome::divisionByZero()->exceptionClass())->toBe('DivisionByZeroError');
    expect(PhpArithmeticOutcome::overflow()->describe())->toContain('overflow');
    expect(PhpArithmeticOutcome::value(42)->toArray())->toBe(['kind' => ArithmeticOutcomeKind::Value->value, 'value' => '42']);
});

it('rejects mismatched target platforms for the arithmetic model', function (): void {
    expect(fn() => new PhpTargetPlatform(phpSeries: '8.3'))->toThrow(InvalidArgumentException::class);
    expect(fn() => new PhpTargetPlatform(intBits: 32))->toThrow(InvalidArgumentException::class);
    expect(fn() => new PhpTargetPlatform(intMin: PHP_INT_MIN + 1))->toThrow(InvalidArgumentException::class);
    expect(fn() => new PhpTargetPlatform(intMax: PHP_INT_MAX - 1))->toThrow(InvalidArgumentException::class);
    expect(fn() => new PhpTargetPlatform(strictTypes: false))->toThrow(InvalidArgumentException::class);
    expect(PhpTargetPlatform::declared()->matchesRuntime())->toBeTrue();
});

it('agrees with a real native PHP process on integer boundary outcomes', function (): void {
    $model = new PhpArithmeticModel();
    $cases = integerBoundaryCases();
    $observations = ArithmeticProbeClient::run($cases);
    expect($observations)->toHaveCount(count($cases));

    foreach ($cases as $index => $case) {
        $observation = $observations[$index];
        $operation = ArithmeticOperation::from($case['operation']);
        $outcome = $model->evaluate($operation, (int) $case['left'], (int) $case['right']);
        $label = "{$case['operation']}({$case['left']}, {$case['right']})";

        expect($observation['phpVersion'])->toStartWith('8.4.');
        expect($observation['phpIntSize'])->toBe(8);
        expect($observation['phpIntMin'])->toBe((string) PHP_INT_MIN);
        expect($observation['phpIntMax'])->toBe((string) PHP_INT_MAX);

        if ($outcome->isValue()) {
            expect($observation['status'])->toBe('value', $label);
            expect($observation['type'])->toBe('int', $label);
            expect($observation['value'])->toBe((string) $outcome->value, $label);
        } elseif ($outcome->isOverflow()) {
            expect($observation['status'])->toBe('value', $label);
            expect($observation['type'])->toBe('float', $label);
        } else {
            expect($observation['status'])->toBe('exception', $label);
            expect($observation['class'])->toBe($outcome->exceptionClass(), $label);
        }
    }
});

it('proves PHP integer bounds and exceptional outcomes in Lean', function (): void {
    $project = new LeanProject(Tools::root(), 'Formal.PhpInt');
    $theorems = [
        'Formal.PhpInt.add_value_iff',
        'Formal.PhpInt.add_overflow_iff',
        'Formal.PhpInt.sub_overflow_iff',
        'Formal.PhpInt.mul_value_iff',
        'Formal.PhpInt.mul_overflow_iff',
        'Formal.PhpInt.intDiv_by_zero',
        'Formal.PhpInt.intDiv_min_neg_one',
        'Formal.PhpInt.intDiv_value_of_safe',
        'Formal.PhpInt.add_max_one_overflow',
        'Formal.PhpInt.add_min_neg_one_overflow',
        'Formal.PhpInt.add_max_zero',
        'Formal.PhpInt.add_min_zero',
        'Formal.PhpInt.sub_min_one_overflow',
        'Formal.PhpInt.sub_max_neg_one_overflow',
        'Formal.PhpInt.mul_min_neg_one_overflow',
        'Formal.PhpInt.mul_max_two_overflow',
        'Formal.PhpInt.mul_min_one',
        'Formal.PhpInt.intDiv_min_neg_one_outcome',
        'Formal.PhpInt.intDiv_min_zero_outcome',
        'Formal.PhpInt.intDiv_zero_zero_outcome',
        'Formal.PhpInt.intDiv_max_neg_one_outcome',
        'Formal.PhpInt.intDiv_min_one_outcome',
        'Formal.PhpInt.intDiv_min_min_outcome',
        'Formal.PhpInt.intDiv_truncates_toward_zero',
        'Formal.PhpInt.add_max_one_separate_from_math',
    ];

    $verifier = new TheoremVerifier();

    foreach ($theorems as $declaration) {
        $result = $verifier->verify($project, $declaration);
        expect($result->status)->toBe(VerificationStatus::Verified, $declaration . ': ' . $result->describe());
        expect($result->isVerified())->toBeTrue($declaration);
        expect($result->disallowedAxioms)->toBe([], $declaration);
    }
})->group('lean');
