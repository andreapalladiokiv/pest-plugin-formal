<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

/**
 * @api
 */
enum BinaryOperator: string
{
    case Add = '+';
    case Subtract = '-';
    case Multiply = '*';
    case LessThan = '<';
    case LessOrEqual = '<=';
    case GreaterThan = '>';
    case GreaterOrEqual = '>=';
    case Equal = '===';
    case NotEqual = '!==';
    case And = '&&';

    /**
     * Higher values bind tighter. Mirrors the documented DSL precedence.
     */
    public function precedence(): int
    {
        return match ($this) {
            self::Add, self::Subtract => 30,
            self::Multiply => 40,
            self::LessThan, self::LessOrEqual, self::GreaterThan, self::GreaterOrEqual, self::Equal, self::NotEqual => 20,
            self::And => 10,
        };
    }

    public function accepts(ExpressionType $left, ExpressionType $right): bool
    {
        return match ($this) {
            self::Add, self::Subtract, self::Multiply => $left === ExpressionType::Integer && $right === ExpressionType::Integer,
            self::LessThan, self::LessOrEqual, self::GreaterThan, self::GreaterOrEqual => $left === ExpressionType::Integer && $right === ExpressionType::Integer,
            self::Equal, self::NotEqual => ($left === ExpressionType::Integer && $right === ExpressionType::Integer)
                || ($left === ExpressionType::Boolean && $right === ExpressionType::Boolean)
                || ($left === ExpressionType::Enum && $right === ExpressionType::Enum),
            self::And => $left === ExpressionType::Boolean && $right === ExpressionType::Boolean,
        };
    }

    public function resultType(): ExpressionType
    {
        return match ($this) {
            self::Add, self::Subtract, self::Multiply => ExpressionType::Integer,
            default => ExpressionType::Boolean,
        };
    }
}
