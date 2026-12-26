<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

/**
 * Shared type identity helpers for enum-bearing expressions. Strict enum
 * identity includes the declaring PHP enum class, never a backing scalar.
  * @api
  */
final class ExpressionDescriptions
{
    public static function enumClass(Expression $expression): ?string
    {
        if ($expression instanceof EnumCaseReference) {
            return $expression->enumClass;
        }

        if ($expression instanceof VariableReference) {
            return $expression->enumClass;
        }

        if ($expression instanceof ResultExpression) {
            return $expression->enumClass;
        }

        if ($expression instanceof ThisExpression) {
            return $expression->enumClass;
        }

        if ($expression instanceof MethodCallExpression) {
            return $expression->enumClass;
        }

        if ($expression instanceof FieldAccessExpression) {
            return $expression->enumClass;
        }

        if ($expression instanceof MatchExpression) {
            return $expression->enumClass();
        }

        return null;
    }

    public static function valueObjectClass(Expression $expression): ?string
    {
        if ($expression instanceof VariableReference) {
            return $expression->valueObjectClass;
        }

        if ($expression instanceof ResultExpression) {
            return $expression->valueObjectClass;
        }

        if ($expression instanceof ThisExpression) {
            return $expression->valueObjectClass;
        }

        if ($expression instanceof MethodCallExpression) {
            return $expression->valueObjectClass;
        }

        if ($expression instanceof FieldAccessExpression) {
            return $expression->valueObjectClass;
        }

        return null;
    }

    public static function describe(Expression $expression): string
    {
        $type = $expression->type();

        if ($type === ExpressionType::Enum) {
            $class = self::enumClass($expression);

            return $class !== null ? "enum {$class}" : 'enum';
        }

        if ($type === ExpressionType::ValueObject) {
            $class = self::valueObjectClass($expression);

            return $class !== null ? "value object {$class}" : 'value object';
        }

        return $type->value;
    }

    /**
     * Deterministically collect all finite enum classes referenced by the
     * expression tree, preserving first-use order.
     *
     * @return list<string>
     */
    public static function enumClasses(Expression $expression): array
    {
        $classes = [];
        self::walk($expression, $classes);

        return array_values(array_unique($classes));
    }

    /**
     * @param  list<string>  $classes
     */
    private static function walk(Expression $expression, array &$classes): void
    {
        if ($expression instanceof EnumCaseReference) {
            $classes[] = $expression->enumClass;

            return;
        }

        if ($expression instanceof ResultExpression) {
            if ($expression->enumClass !== null) {
                $classes[] = $expression->enumClass;
            }

            return;
        }

        if ($expression instanceof ThisExpression) {
            if ($expression->enumClass !== null) {
                $classes[] = $expression->enumClass;
            }

            return;
        }

        if ($expression instanceof MethodCallExpression) {
            if ($expression->enumClass !== null) {
                $classes[] = $expression->enumClass;
            }

            foreach ($expression->arguments as $argument) {
                self::walk($argument, $classes);
            }

            return;
        }

        if ($expression instanceof FieldAccessExpression) {
            if ($expression->enumClass !== null) {
                $classes[] = $expression->enumClass;
            }

            self::walk($expression->object, $classes);

            return;
        }

        if ($expression instanceof BinaryExpression) {
            $leftEnum = self::enumClass($expression->left);
            $rightEnum = self::enumClass($expression->right);

            if ($leftEnum !== null) {
                $classes[] = $leftEnum;
            }

            if ($rightEnum !== null) {
                $classes[] = $rightEnum;
            }

            self::walk($expression->left, $classes);
            self::walk($expression->right, $classes);

            return;
        }

        if ($expression instanceof MatchExpression) {
            self::walk($expression->subject, $classes);

            foreach ($expression->arms as $arm) {
                foreach ($arm->cases as $case) {
                    $classes[] = $case->enumClass;
                }

                self::walk($arm->result, $classes);
            }
        }
    }
}
