<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

final readonly class BinaryExpression implements Expression
{
    public function __construct(
        public BinaryOperator $operator,
        public Expression $left,
        public Expression $right,
        public ?SourceSpan $span = null,
    ) {
        $leftType = $left->type();
        $rightType = $right->type();

        if (! $operator->accepts($leftType, $rightType)) {
            throw new ExpressionTypeException(sprintf(
                'Operator %s cannot combine %s and %s.',
                $operator->value,
                $leftType->value,
                $rightType->value,
            ));
        }
    }

    public function type(): ExpressionType
    {
        return $this->operator->resultType();
    }

    public function span(): ?SourceSpan
    {
        return $this->span;
    }
}
