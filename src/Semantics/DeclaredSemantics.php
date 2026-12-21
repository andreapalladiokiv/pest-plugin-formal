<?php

declare(strict_types=1);

namespace Pest\Formal\Semantics;

use InvalidArgumentException;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BinaryOperator;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableReference;

/**
 * Independent evaluator for the declared unbounded-integer semantics.
 *
 * This is the reference replay used to recheck SMT models, bounded search
 * witnesses and CLI replays. It never executes PHP closures and never uses
 * PHP floating point. Integer values are arbitrary precision decimal.
 */
final readonly class DeclaredSemantics
{
    public const string NAME = 'pest-formal.unbounded-integers';

    public const int VERSION = 1;

    /**
     * @param  array<string, mixed>  $assignments
     */
    public function replay(PropertySpecification $property, array $assignments): SemanticReplay
    {
        $environment = $this->normalizeAssignments($property, $assignments);
        $assumption = $this->evaluateBoolean($property->assumption, $environment);
        $conclusion = $this->evaluateBoolean($property->conclusion, $environment);

        return new SemanticReplay($assumption, $conclusion);
    }

    /**
     * @param  array<string, mixed>  $assignments
     */
    public function tryReplay(PropertySpecification $property, array $assignments): SemanticReplay
    {
        try {
            return $this->replay($property, $assignments);
        } catch (InvalidArgumentException $exception) {
            return SemanticReplay::failed($exception->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $assignments
     * @return array<string, BigInteger|bool>
     */
    public function normalizeAssignments(PropertySpecification $property, array $assignments): array
    {
        $normalized = [];
        $bindings = [];

        foreach ($property->bindings as $binding) {
            $bindings[$binding->name] = $binding;

            if (! array_key_exists($binding->name, $assignments)) {
                throw new InvalidArgumentException("Missing assignment for variable {$binding->name}.");
            }

            $normalized[$binding->name] = self::normalizeValue($binding, $assignments[$binding->name]);
        }

        foreach (array_keys($assignments) as $name) {
            if (! isset($bindings[$name])) {
                throw new InvalidArgumentException("Unknown assignment variable: {$name}");
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $assignments
     */
    public function evaluate(Expression $expression, array $assignments): BigInteger|bool
    {
        $normalized = [];

        foreach ($assignments as $name => $value) {
            if (is_bool($value)) {
                $normalized[$name] = $value;
            } elseif ($value instanceof BigInteger) {
                $normalized[$name] = $value;
            } elseif (is_int($value)) {
                $normalized[$name] = BigInteger::fromInt($value);
            } elseif (is_string($value)) {
                $normalized[$name] = BigInteger::fromDecimal($value);
            } else {
                throw new InvalidArgumentException("Unsupported assignment value for variable {$name}.");
            }
        }

        return $this->evaluateExpression($expression, $normalized);
    }

    /**
     * @param  array<string, BigDecimal|bool>|array<string, BigInteger|bool>  $environment
     */
    private function evaluateExpression(Expression $expression, array $environment): BigInteger|bool
    {
        if ($expression instanceof IntegerLiteral) {
            return BigInteger::fromInt($expression->value);
        }

        if ($expression instanceof BooleanLiteral) {
            return $expression->value;
        }

        if ($expression instanceof VariableReference) {
            if (! array_key_exists($expression->name, $environment)) {
                $location = $expression->span() !== null ? $expression->span()->format().': ' : '';
                throw new InvalidArgumentException("{$location}Unknown variable: {$expression->name}");
            }

            $value = $environment[$expression->name];

            if ($expression->type === ExpressionType::Integer && ! $value instanceof BigInteger) {
                throw new InvalidArgumentException("Variable {$expression->name} requires an integer assignment.");
            }

            if ($expression->type === ExpressionType::Boolean && ! is_bool($value)) {
                throw new InvalidArgumentException("Variable {$expression->name} requires a Boolean assignment.");
            }

            return $value;
        }

        if ($expression instanceof BinaryExpression) {
            return $this->evaluateBinary($expression, $environment);
        }

        throw new InvalidArgumentException('Unsupported expression class: '.$expression::class);
    }

    /**
     * @param  array<string, BigInteger|bool>  $environment
     */
    private function evaluateBinary(BinaryExpression $expression, array $environment): BigInteger|bool
    {
        if ($expression->operator === BinaryOperator::And) {
            $left = $this->evaluateExpression($expression->left, $environment);
            $right = $this->evaluateExpression($expression->right, $environment);

            if (! is_bool($left) || ! is_bool($right)) {
                throw new InvalidArgumentException('Conjunction requires Boolean operands.');
            }

            return $left && $right;
        }

        $left = $this->evaluateExpression($expression->left, $environment);
        $right = $this->evaluateExpression($expression->right, $environment);

        if (! $left instanceof BigInteger || ! $right instanceof BigInteger) {
            throw new InvalidArgumentException("Operator {$expression->operator->value} requires integer operands.");
        }

        return match ($expression->operator) {
            BinaryOperator::Add => $left->add($right),
            BinaryOperator::Subtract => $left->subtract($right),
            BinaryOperator::LessThan => $left->compareTo($right) < 0,
            BinaryOperator::LessOrEqual => $left->compareTo($right) <= 0,
            BinaryOperator::GreaterThan => $left->compareTo($right) > 0,
            BinaryOperator::GreaterOrEqual => $left->compareTo($right) >= 0,
            BinaryOperator::Equal => $left->equals($right),
            BinaryOperator::NotEqual => ! $left->equals($right),
            default => throw new InvalidArgumentException("Unsupported operator {$expression->operator->value}."),
        };
    }

    /**
     * @param  array<string, BigInteger|bool>  $environment
     */
    private function evaluateBoolean(Expression $expression, array $environment): bool
    {
        $value = $this->evaluateExpression($expression, $environment);

        if (! is_bool($value)) {
            throw new InvalidArgumentException('Expected a Boolean expression during semantics replay.');
        }

        return $value;
    }

    private static function normalizeValue(VariableBinding $binding, mixed $value): BigInteger|bool
    {
        if ($binding->type === ExpressionType::Boolean) {
            if (! is_bool($value)) {
                throw new InvalidArgumentException("Assignment for Boolean variable {$binding->name} must be a bool.");
            }

            return $value;
        }

        if ($value instanceof BigInteger) {
            return $value;
        }

        if (is_int($value)) {
            return BigInteger::fromInt($value);
        }

        if (is_string($value)) {
            return BigInteger::fromDecimal($value);
        }

        throw new InvalidArgumentException("Assignment for integer variable {$binding->name} must be an integer or decimal string.");
    }
}
