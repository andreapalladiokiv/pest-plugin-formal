<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

/**
 * @api
 */
enum ArithmeticObligationKind: string
{
    case Range = 'range';
    case ValidDivisor = 'valid_divisor';

    public function describe(): string
    {
        return match ($this) {
            self::Range => 'intermediate range stays within the declared signed 64-bit PHP bounds',
            self::ValidDivisor => 'divisor is non-zero and not PHP_INT_MIN / -1',
        };
    }
}
