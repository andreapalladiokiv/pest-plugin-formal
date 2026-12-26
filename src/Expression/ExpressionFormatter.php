<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;

/**
 * Human-readable PHP-like rendering of a model expression for reports.
  * @api
  */
final class ExpressionFormatter
{
    public static function format(Expression $expression): string
    {
        if ($expression instanceof IntegerLiteral) {
            return $expression->value < 0 ? '(' . $expression->value . ')' : (string) $expression->value;
        }

        if ($expression instanceof BooleanLiteral) {
            return $expression->value ? 'true' : 'false';
        }

        if ($expression instanceof VariableReference) {
            return '$' . $expression->name;
        }

        if ($expression instanceof ResultExpression) {
            return $expression->formatDeclaration();
        }

        if ($expression instanceof ThisExpression) {
            return '$this';
        }

        if ($expression instanceof MethodCallExpression) {
            return $expression->formatDeclaration();
        }

        if ($expression instanceof FieldAccessExpression) {
            $base = self::format($expression->object);

            if ($expression->object instanceof BinaryExpression || $expression->object instanceof MatchExpression) {
                $base = '(' . $base . ')';
            }

            return $base . '->' . $expression->fieldName;
        }

        if ($expression instanceof EnumCaseReference) {
            return '\\' . $expression->enumClass . '::' . $expression->caseName;
        }

        if ($expression instanceof MatchExpression) {
            $arms = array_map(
                static fn(MatchArm $arm): string => implode(', ', array_map(
                    static fn(EnumCaseReference $case): string => self::format($case),
                    $arm->cases,
                )) . ' => ' . self::format($arm->result),
                $expression->arms,
            );

            return 'match (' . self::format($expression->subject) . ') { ' . implode(', ', $arms) . ' }';
        }

        if ($expression instanceof BinaryExpression) {
            return sprintf(
                '(%s %s %s)',
                self::format($expression->left),
                $expression->operator->value,
                self::format($expression->right),
            );
        }

        throw new InvalidArgumentException('Unsupported expression class for formatting: ' . $expression::class);
    }
}
