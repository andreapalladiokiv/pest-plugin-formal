<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class ArithmeticVariable implements ArithmeticExpression
{
    public function __construct(public string $name)
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Arithmetic variable name must not be empty.');
        }
    }

    public function variables(): array
    {
        return [$this->name];
    }

    public function format(): string
    {
        return '$' . $this->name;
    }
}
