<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

/**
 * Integer-only arithmetic expression used as input to range and divisor
 * obligations. It is a separate model from the property DSL so unsupported
 * PHP source constructs never enter the proof fragment implicitly.
  * @api
  */
interface ArithmeticExpression
{
    /**
     * Ordered unique variable names referenced by this expression.
     *
     * @return list<string>
     */
    public function variables(): array;

    /**
     * Human-readable PHP-like rendering for diagnostics.
     */
    public function format(): string;
}
