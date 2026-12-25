<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

/**
 * A formal arithmetic model that can be compared with native PHP execution.
  * @api
  */
interface ArithmeticModel
{
    public function evaluate(ArithmeticOperation $operation, int $left, int $right): PhpArithmeticOutcome;
}
