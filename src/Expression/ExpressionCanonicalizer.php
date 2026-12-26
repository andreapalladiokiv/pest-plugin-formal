<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;

/**
 * Canonical, source-independent string form of a typed expression.
 * Shared by property fingerprints and contract equivalence checks.
  * @api
  */
final class ExpressionCanonicalizer
{
    public static function canonical(Expression $expression): string
    {
        if ($expression instanceof IntegerLiteral) {
            return 'int:' . $expression->value;
        }

        if ($expression instanceof BooleanLiteral) {
            return 'bool:' . ($expression->value ? 'true' : 'false');
        }

        if ($expression instanceof VariableReference) {
            return 'var:' . $expression->name . ':' . $expression->type->value
                . ($expression->enumClass !== null ? ':' . $expression->enumClass : '');
        }

        if ($expression instanceof EnumCaseReference) {
            return 'enum:' . $expression->enumClass . '::' . $expression->caseName;
        }

        if ($expression instanceof MatchExpression) {
            $arms = array_map(
                static fn(MatchArm $arm): string => '(' . implode(',', array_map(
                    static fn(EnumCaseReference $case): string => self::canonical($case),
                    $arm->cases,
                )) . '=>' . self::canonical($arm->result) . ')',
                $expression->arms,
            );

            return 'match:' . self::canonical($expression->subject) . ':[' . implode(',', $arms) . ']';
        }

        if ($expression instanceof BinaryExpression) {
            return '(' . $expression->operator->value . ' ' . self::canonical($expression->left) . ' ' . self::canonical($expression->right) . ')';
        }

        throw new InvalidArgumentException('Unsupported expression class for canonicalization: ' . $expression::class);
    }
}
