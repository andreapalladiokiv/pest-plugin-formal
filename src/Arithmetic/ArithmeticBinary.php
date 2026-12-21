<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

/**
 * @api
 */
final readonly class ArithmeticBinary implements ArithmeticExpression
{
    public function __construct(
        public ArithmeticOperation $operation,
        public ArithmeticExpression $left,
        public ArithmeticExpression $right,
    ) {}

    public function variables(): array
    {
        return array_values(array_unique([
            ...$this->left->variables(),
            ...$this->right->variables(),
        ]));
    }

    public function format(): string
    {
        if ($this->operation === ArithmeticOperation::IntDiv) {
            return sprintf('intdiv(%s, %s)', $this->left->format(), $this->right->format());
        }

        return sprintf(
            '(%s %s %s)',
            $this->left->format(),
            $this->operation->symbol(),
            $this->right->format(),
        );
    }
}
