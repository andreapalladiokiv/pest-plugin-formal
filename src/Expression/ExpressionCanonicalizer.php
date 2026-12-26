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
    /**
     * @param  array<string, string>  $variableAliases  Optional canonical
     *         replacement for specific variable names, such as a model
     *         property's result binding.
     */
    public static function canonical(Expression $expression, array $variableAliases = []): string
    {
        if ($expression instanceof IntegerLiteral) {
            return 'int:' . $expression->value;
        }

        if ($expression instanceof BooleanLiteral) {
            return 'bool:' . ($expression->value ? 'true' : 'false');
        }

        if ($expression instanceof VariableReference) {
            if (isset($variableAliases[$expression->name])) {
                return $variableAliases[$expression->name];
            }

            return 'var:' . $expression->name . ':' . $expression->type->value
                . ($expression->enumClass !== null ? ':' . $expression->enumClass : '')
                . ($expression->valueObjectClass !== null ? ':' . $expression->valueObjectClass : '');
        }

        if ($expression instanceof ResultExpression) {
            return self::resultMarker($expression->type, $expression->enumClass, $expression->valueObjectClass);
        }

        if ($expression instanceof ThisExpression) {
            return 'this:' . $expression->type->value
                . ($expression->enumClass !== null ? ':' . $expression->enumClass : '')
                . ($expression->valueObjectClass !== null ? ':' . $expression->valueObjectClass : '');
        }

        if ($expression instanceof FieldAccessExpression) {
            return 'field:' . self::canonical($expression->object, $variableAliases) . '->' . $expression->fieldName
                . ':' . $expression->type->value
                . ($expression->enumClass !== null ? ':' . $expression->enumClass : '')
                . ($expression->valueObjectClass !== null ? ':' . $expression->valueObjectClass : '');
        }

        if ($expression instanceof MethodCallExpression) {
            $arguments = array_map(
                static fn(Expression $argument): string => self::canonical($argument, $variableAliases),
                $expression->arguments,
            );

            return 'call:' . $expression->methodName . '(' . implode(',', $arguments) . '):' . $expression->type->value
                . ($expression->enumClass !== null ? ':' . $expression->enumClass : '')
                . ($expression->valueObjectClass !== null ? ':' . $expression->valueObjectClass : '');
        }

        if ($expression instanceof EnumCaseReference) {
            return 'enum:' . $expression->enumClass . '::' . $expression->caseName;
        }

        if ($expression instanceof MatchExpression) {
            $arms = array_map(
                static fn(MatchArm $arm): string => '(' . implode(',', array_map(
                    static fn(EnumCaseReference $case): string => self::canonical($case, $variableAliases),
                    $arm->cases,
                )) . '=>' . self::canonical($arm->result, $variableAliases) . ')',
                $expression->arms,
            );

            return 'match:' . self::canonical($expression->subject, $variableAliases) . ':[' . implode(',', $arms) . ']';
        }

        if ($expression instanceof BinaryExpression) {
            return '(' . $expression->operator->value . ' ' . self::canonical($expression->left, $variableAliases) . ' ' . self::canonical($expression->right, $variableAliases) . ')';
        }

        throw new InvalidArgumentException('Unsupported expression class for canonicalization: ' . $expression::class);
    }

    public static function resultMarker(ExpressionType $type, ?string $enumClass = null, ?string $valueObjectClass = null): string
    {
        return 'result:' . $type->value
            . ($enumClass !== null ? ':' . $enumClass : '')
            . ($valueObjectClass !== null ? ':' . $valueObjectClass : '');
    }
}
