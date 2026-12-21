<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Source\PhpTargetPlatform;
use RuntimeException;

/**
 * Model of PHP 8.4 signed 64-bit integer arithmetic with explicit overflow
 * and exceptional outcomes. Operations are evaluated with arbitrary-precision
 * decimal integers and then checked against the declared target bounds, so the
 * model is independent of native PHP overflow promotion.
  * @api
  */
final readonly class PhpArithmeticModel implements ArithmeticModel
{
    public function __construct(
        public PhpTargetPlatform $platform = new PhpTargetPlatform,
    ) {}

    public function evaluate(ArithmeticOperation $operation, int $left, int $right): PhpArithmeticOutcome
    {
        if ($operation === ArithmeticOperation::IntDiv) {
            if ($right === 0) {
                return PhpArithmeticOutcome::divisionByZero();
            }

            if ($left === $this->platform->intMin && $right === -1) {
                return PhpArithmeticOutcome::arithmeticError();
            }

            $quotient = BigInteger::fromInt($left)
                ->truncatedQuotient(BigInteger::fromInt($right));

            return PhpArithmeticOutcome::value($quotient->toInt('intdiv result'));
        }

        $leftValue = BigInteger::fromInt($left);
        $rightValue = BigInteger::fromInt($right);
        $result = match ($operation) {
            ArithmeticOperation::Add => $leftValue->add($rightValue),
            ArithmeticOperation::Subtract => $leftValue->subtract($rightValue),
            ArithmeticOperation::Multiply => $leftValue->multiply($rightValue),
            ArithmeticOperation::IntDiv => throw new \LogicException('Unreachable intdiv branch.'),
        };
        $minimum = BigInteger::fromInt($this->platform->intMin);
        $maximum = BigInteger::fromInt($this->platform->intMax);

        if ($result->compareTo($minimum) < 0 || $result->compareTo($maximum) > 0) {
            return PhpArithmeticOutcome::overflow();
        }

        return PhpArithmeticOutcome::value($result->toInt('arithmetic result'));
    }

    public function assertRuntimeMatchesTarget(): void
    {
        if (! $this->platform->matchesRuntime()) {
            throw new RuntimeException(
                'Current PHP runtime does not match the declared arithmetic target: '.$this->platform->describe(),
            );
        }
    }
}
