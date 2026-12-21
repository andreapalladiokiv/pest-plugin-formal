<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

/**
 * Native signed-integer operations modelled for the declared PHP target.
 *
 * Ordinary PHP `/` is floating-point division and is intentionally excluded;
 * only `intdiv()` denotes integer division in the model.
  * @api
  */
enum ArithmeticOperation: string
{
    case Add = 'add';
    case Subtract = 'subtract';
    case Multiply = 'multiply';
    case IntDiv = 'intdiv';

    public function symbol(): string
    {
        return match ($this) {
            self::Add => '+',
            self::Subtract => '-',
            self::Multiply => '*',
            self::IntDiv => 'intdiv',
        };
    }

    public function describe(): string
    {
        return $this === self::IntDiv ? 'intdiv(left, right)' : "left {$this->symbol()} right";
    }
}
