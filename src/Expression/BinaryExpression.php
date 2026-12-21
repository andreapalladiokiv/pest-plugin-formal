<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

/**
 * @api
 */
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
                ExpressionDescriptions::describe($left),
                ExpressionDescriptions::describe($right),
            ));
        }

        if ($leftType === ExpressionType::Enum
            && in_array($operator, [BinaryOperator::Equal, BinaryOperator::NotEqual], true)) {
            $leftEnum = ExpressionDescriptions::enumClass($left);
            $rightEnum = ExpressionDescriptions::enumClass($right);

            if ($leftEnum !== $rightEnum) {
                throw new ExpressionTypeException(sprintf(
                    'Operator %s cannot compare strict enum identities %s and %s.',
                    $operator->value,
                    (string) $leftEnum,
                    (string) $rightEnum,
                ));
            }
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
