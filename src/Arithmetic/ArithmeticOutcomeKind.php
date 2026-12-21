<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

/**
 * Formal outcome classes kept separate from unbounded mathematical integers.
  * @api
  */
enum ArithmeticOutcomeKind: string
{
    case Value = 'value';
    case Overflow = 'overflow';
    case DivisionByZero = 'division_by_zero';
    case ArithmeticError = 'arithmetic_error';
}
