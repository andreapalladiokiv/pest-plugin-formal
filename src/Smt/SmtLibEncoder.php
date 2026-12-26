<?php

declare(strict_types=1);

namespace Pest\Formal\Smt;

use InvalidArgumentException;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BinaryOperator;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\VariableReference;

/**
 * Encodes the typed expression DSL as SMT-LIB2 over unbounded Int and Bool.
 * Variable names are mapped to deterministic hygienic SMT symbols.
 */
final readonly class SmtLibEncoder
{
    public function encode(PropertySpecification $property): SmtEncoding
    {
        $environment = $property->environment();
        $environment->check($property->assumption);
        $environment->check($property->conclusion);

        $names = [];
        $symbols = [];
        $types = [];
        $declarations = [];

        foreach ($property->bindings as $index => $binding) {
            if ($binding->type === ExpressionType::Enum) {
                throw new InvalidArgumentException(
                    "SMT encoding does not support finite enum binding {$binding->name} ({$binding->enumClass}); use Lean obligations for finite enums.",
                );
            }

            $sanitized = preg_replace('/[^A-Za-z0-9_]/', '_', $binding->name) ?? 'x';
            $sanitized = trim($sanitized, '_');

            if ($sanitized === '') {
                $sanitized = 'x';
            }

            $symbol = "v{$index}_{$sanitized}";
            $names[$binding->name] = $symbol;
            $symbols[$binding->name] = $symbol;
            $smtType = $binding->type === ExpressionType::Integer ? 'Int' : 'Bool';
            $types[$binding->name] = $smtType;
            $declarations[] = "(declare-const {$symbol} {$smtType})";
        }

        $assumption = $this->encodeBoolean($property->assumption, $names);
        $conclusion = $this->encodeBoolean($property->conclusion, $names);

        return new SmtEncoding(
            declarations: implode("\n", $declarations),
            assumption: $assumption,
            violation: "(not {$conclusion})",
            symbols: $symbols,
            types: $types,
        );
    }

    /**
     * @param  array<string, string>  $names
     */
    private function encodeBoolean(Expression $expression, array $names): string
    {
        if ($expression instanceof BooleanLiteral) {
            return $expression->value ? 'true' : 'false';
        }

        if ($expression instanceof VariableReference && $expression->type === ExpressionType::Boolean) {
            return $names[$expression->name] ?? throw new InvalidArgumentException("Unknown variable: {$expression->name}");
        }

        if ($expression instanceof BinaryExpression) {
            return match ($expression->operator) {
                BinaryOperator::And => '(and ' . $this->encodeBoolean($expression->left, $names) . ' ' . $this->encodeBoolean($expression->right, $names) . ')',
                BinaryOperator::LessThan => '(> ' . $this->encodeInteger($expression->right, $names) . ' ' . $this->encodeInteger($expression->left, $names) . ')',
                BinaryOperator::LessOrEqual => '(<= ' . $this->encodeInteger($expression->left, $names) . ' ' . $this->encodeInteger($expression->right, $names) . ')',
                BinaryOperator::GreaterThan => '(< ' . $this->encodeInteger($expression->right, $names) . ' ' . $this->encodeInteger($expression->left, $names) . ')',
                BinaryOperator::GreaterOrEqual => '(>= ' . $this->encodeInteger($expression->left, $names) . ' ' . $this->encodeInteger($expression->right, $names) . ')',
                BinaryOperator::Equal => '(= ' . $this->encodeInteger($expression->left, $names) . ' ' . $this->encodeInteger($expression->right, $names) . ')',
                BinaryOperator::NotEqual => '(not (= ' . $this->encodeInteger($expression->left, $names) . ' ' . $this->encodeInteger($expression->right, $names) . '))',
                default => throw new InvalidArgumentException("Unsupported Boolean operator: {$expression->operator->value}"),
            };
        }

        throw new InvalidArgumentException('Expected a Boolean expression, got ' . $expression::class . '.');
    }

    /**
     * @param  array<string, string>  $names
     */
    private function encodeInteger(Expression $expression, array $names): string
    {
        if ($expression instanceof IntegerLiteral) {
            if ($expression->value >= 0) {
                return (string) $expression->value;
            }

            return '(- ' . BigInteger::fromInt($expression->value)->negate()->toDecimal() . ')';
        }

        if ($expression instanceof VariableReference) {
            return $names[$expression->name] ?? throw new InvalidArgumentException("Unknown variable: {$expression->name}");
        }

        if ($expression instanceof BinaryExpression) {
            $left = $this->encodeInteger($expression->left, $names);
            $right = $this->encodeInteger($expression->right, $names);

            return match ($expression->operator) {
                BinaryOperator::Add => "(+ {$left} {$right})",
                BinaryOperator::Subtract => "(- {$left} {$right})",
                BinaryOperator::Multiply => "(* {$left} {$right})",
                default => throw new InvalidArgumentException("Unsupported integer operator: {$expression->operator->value}"),
            };
        }

        throw new InvalidArgumentException('Expected an integer expression, got ' . $expression::class . '.');
    }
}
