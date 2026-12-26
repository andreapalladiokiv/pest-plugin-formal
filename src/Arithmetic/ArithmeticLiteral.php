<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

/**
 * @api
 */
final readonly class ArithmeticLiteral implements ArithmeticExpression
{
    public function __construct(public int $value) {}

    public function variables(): array
    {
        return [];
    }

    public function format(): string
    {
        return $this->value < 0 ? '(' . $this->value . ')' : (string) $this->value;
    }
}
