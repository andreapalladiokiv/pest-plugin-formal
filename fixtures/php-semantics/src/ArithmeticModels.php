<?php

declare(strict_types=1);

namespace PestFormalFixture\PhpSemantics\Mutants;

use Pest\Formal\Arithmetic\ArithmeticModel;
use Pest\Formal\Arithmetic\ArithmeticOperation;
use Pest\Formal\Arithmetic\PhpArithmeticModel;
use Pest\Formal\Arithmetic\PhpArithmeticOutcome;

/**
 * Intentional rounding mutant: valid intdiv truncates toward zero in PHP,
 * while this model rounds negative non-divisible quotients toward -infinity.
 */
final readonly class RoundingDivisionModel implements ArithmeticModel
{
    public function __construct(private PhpArithmeticModel $base = new PhpArithmeticModel()) {}

    public function evaluate(ArithmeticOperation $operation, int $left, int $right): PhpArithmeticOutcome
    {
        $outcome = $this->base->evaluate($operation, $left, $right);

        if ($operation !== ArithmeticOperation::IntDiv || ! $outcome->isValue() || $outcome->value === null) {
            return $outcome;
        }

        if (($left % $right) !== 0 && (($left < 0) !== ($right < 0))) {
            return PhpArithmeticOutcome::value($outcome->value - 1);
        }

        return $outcome;
    }
}

/**
 * Intentional bound mutant: treats PHP_INT_MAX as overflowing for addition
 * even though it is inside the declared signed 64-bit range.
 */
final readonly class BoundMutationModel implements ArithmeticModel
{
    public function __construct(private PhpArithmeticModel $base = new PhpArithmeticModel()) {}

    public function evaluate(ArithmeticOperation $operation, int $left, int $right): PhpArithmeticOutcome
    {
        $outcome = $this->base->evaluate($operation, $left, $right);

        if ($operation === ArithmeticOperation::Add
            && $outcome->isValue()
            && $outcome->value === PHP_INT_MAX) {
            return PhpArithmeticOutcome::overflow();
        }

        return $outcome;
    }
}
