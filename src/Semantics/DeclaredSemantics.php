<?php

declare(strict_types=1);

namespace Pest\Formal\Semantics;

use Closure;
use InvalidArgumentException;
use Pest\Formal\Domain\EnumValue;
use Pest\Formal\Domain\ValueObjectValue;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BinaryOperator;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\EnumCaseReference;
use Pest\Formal\Expression\ExpressionDescriptions;
use Pest\Formal\Expression\FieldAccessExpression;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\MatchExpression;
use Pest\Formal\Expression\MethodCallExpression;
use Pest\Formal\Expression\ResultExpression;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableReference;

/**
 * Independent evaluator for the declared unbounded-integer semantics.
 *
 * This is the reference replay used to recheck SMT models, bounded search
 * witnesses and CLI replays. It never executes PHP closures and never uses
 * PHP floating point. Integer values are arbitrary precision decimal.
  * @api
  */
final readonly class DeclaredSemantics
{
    public const string NAME = 'pest-formal.unbounded-integers';

    public const int VERSION = 1;

    /**
     * @param  (Closure(MethodCallExpression, list<BigInteger|bool|EnumValue|ValueObjectValue>): (BigInteger|bool|EnumValue|ValueObjectValue))|null  $methodCall
     */
    public function __construct(
        private ?Closure $methodCall = null,
    ) {}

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
     * @return array<string, BigInteger|bool|EnumValue|ValueObjectValue>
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
    /**
     * @param  array<string, mixed>  $assignments
     * @param  (Closure(MethodCallExpression, list<BigInteger|bool|EnumValue|ValueObjectValue>): (BigInteger|bool|EnumValue|ValueObjectValue))|null  $methodCall
     */
    public function evaluate(Expression $expression, array $assignments, ?Closure $methodCall = null): BigInteger|bool|EnumValue|ValueObjectValue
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
            } elseif ($value instanceof EnumValue) {
                $normalized[$name] = $value;
            } elseif ($value instanceof \UnitEnum) {
                $normalized[$name] = new EnumValue($value::class, $value->name);
            } elseif ($value instanceof ValueObjectValue) {
                $normalized[$name] = $value;
            } else {
                throw new InvalidArgumentException("Unsupported assignment value for variable {$name}.");
            }
        }

        return $this->evaluateExpression($expression, $normalized, $methodCall ?? $this->methodCall);
    }

    /**
     * @param  array<string, BigInteger|bool|EnumValue|ValueObjectValue>  $environment
     * @param  (Closure(MethodCallExpression, list<BigInteger|bool|EnumValue|ValueObjectValue>): (BigInteger|bool|EnumValue|ValueObjectValue))|null  $methodCall
     */
    private function evaluateExpression(Expression $expression, array $environment, ?Closure $methodCall): BigInteger|bool|EnumValue|ValueObjectValue
    {
        if ($expression instanceof IntegerLiteral) {
            return BigInteger::fromInt($expression->value);
        }

        if ($expression instanceof BooleanLiteral) {
            return $expression->value;
        }

        if ($expression instanceof EnumCaseReference) {
            return new EnumValue($expression->enumClass, $expression->caseName, $expression->span);
        }

        if ($expression instanceof VariableReference) {
            if (! array_key_exists($expression->name, $environment)) {
                $location = $expression->span() !== null ? $expression->span()->format() . ': ' : '';
                throw new InvalidArgumentException("{$location}Unknown variable: {$expression->name}");
            }

            return $this->typedValue(
                $environment[$expression->name],
                $expression->type,
                $expression->enumClass,
                "Variable {$expression->name}",
                $expression->valueObjectClass,
            );
        }

        if ($expression instanceof \Pest\Formal\Expression\ThisExpression) {
            if (! array_key_exists(\Pest\Formal\Expression\ThisExpression::ASSIGNMENT_KEY, $environment)) {
                $location = $expression->span() !== null ? $expression->span()->format() . ': ' : '';
                throw new InvalidArgumentException("{$location}Receiver value \$this was not supplied for this contract condition.");
            }

            return $this->typedValue(
                $environment[\Pest\Formal\Expression\ThisExpression::ASSIGNMENT_KEY],
                $expression->type,
                $expression->enumClass,
                'Receiver $this',
                $expression->valueObjectClass,
            );
        }

        if ($expression instanceof ResultExpression) {
            if (! array_key_exists(ResultExpression::ASSIGNMENT_KEY, $environment)) {
                $location = $expression->span() !== null ? $expression->span()->format() . ': ' : '';
                throw new InvalidArgumentException("{$location}Contract result value was not supplied for {$expression->formatDeclaration()}.");
            }

            return $this->typedValue(
                $environment[ResultExpression::ASSIGNMENT_KEY],
                $expression->type,
                $expression->enumClass,
                "Contract result {$expression->formatDeclaration()}",
                $expression->valueObjectClass,
            );
        }

        if ($expression instanceof FieldAccessExpression) {
            $object = $this->evaluateExpression($expression->object, $environment, $methodCall);

            if (! $object instanceof ValueObjectValue) {
                throw new InvalidArgumentException(
                    "Field access ->{$expression->fieldName} requires a mapped value object value.",
                );
            }

            $expectedClass = ExpressionDescriptions::valueObjectClass($expression->object);

            if ($expectedClass !== null && strcasecmp($object->mapping->class, $expectedClass) !== 0) {
                throw new InvalidArgumentException(
                    "Field access ->{$expression->fieldName} requires value object {$expectedClass}, got {$object->mapping->class}.",
                );
            }

            $raw = $object->get($expression->runtimeFieldName ?? $expression->fieldName);

            return $this->fieldModelValue($expression, $raw);
        }

        if ($expression instanceof MethodCallExpression) {
            $arguments = [];

            foreach ($expression->arguments as $argument) {
                $arguments[] = $this->evaluateExpression($argument, $environment, $methodCall);
            }

            if ($methodCall === null) {
                $location = $expression->span() !== null ? $expression->span()->format() . ': ' : '';
                throw new InvalidArgumentException(
                    "{$location}Contract method call {$expression->formatDeclaration()} cannot be evaluated without a method-call evaluator. Extra method calls have no direct translation to Lean or pure declared semantics; use checkContract() or sampledPhpCheck() for sampled PHP checks.",
                );
            }

            $value = $methodCall($expression, $arguments);

            return $this->typedValue(
                $value,
                $expression->type,
                $expression->enumClass,
                "Contract call {$expression->formatDeclaration()}",
                $expression->valueObjectClass,
            );
        }

        if ($expression instanceof MatchExpression) {
            $subject = $this->evaluateExpression($expression->subject, $environment, $methodCall);

            if (! $subject instanceof EnumValue) {
                throw new InvalidArgumentException('Match requires a finite enum subject.');
            }

            $subjectClass = \Pest\Formal\Expression\ExpressionDescriptions::enumClass($expression->subject);

            if ($subject->enumClass !== $subjectClass) {
                throw new InvalidArgumentException(sprintf(
                    'Match subject requires enum %s, got enum %s.',
                    (string) $subjectClass,
                    $subject->enumClass,
                ));
            }

            foreach ($expression->arms as $arm) {
                foreach ($arm->cases as $case) {
                    if ($case->caseName === $subject->caseName) {
                        return $this->evaluateExpression($arm->result, $environment, $methodCall);
                    }
                }
            }

            throw new InvalidArgumentException(
                "Match on {$subject->enumClass} has no branch for case {$subject->caseName}.",
            );
        }

        if ($expression instanceof BinaryExpression) {
            return $this->evaluateBinary($expression, $environment, $methodCall);
        }

        throw new InvalidArgumentException('Unsupported expression class: ' . $expression::class);
    }

    private function typedValue(mixed $value, ExpressionType $type, ?string $enumClass, string $label, ?string $valueObjectClass = null): BigInteger|bool|EnumValue|ValueObjectValue
    {
        if ($type === ExpressionType::Integer) {
            if (! $value instanceof BigInteger) {
                throw new InvalidArgumentException("{$label} requires an integer assignment.");
            }

            return $value;
        }

        if ($type === ExpressionType::Boolean) {
            if (! is_bool($value)) {
                throw new InvalidArgumentException("{$label} requires a Boolean assignment.");
            }

            return $value;
        }

        if ($type === ExpressionType::ValueObject) {
            if (! $value instanceof ValueObjectValue) {
                throw new InvalidArgumentException("{$label} requires a mapped value-object value.");
            }

            if ($valueObjectClass !== null && strcasecmp($value->mapping->class, $valueObjectClass) !== 0) {
                throw new InvalidArgumentException(sprintf(
                    '%s requires value object %s, got %s.',
                    $label,
                    $valueObjectClass,
                    $value->mapping->class,
                ));
            }

            return $value;
        }

        if (! $value instanceof EnumValue) {
            throw new InvalidArgumentException("{$label} requires an enum case assignment.");
        }

        if ($value->enumClass !== $enumClass) {
            throw new InvalidArgumentException(sprintf(
                '%s requires enum %s, got enum %s.',
                $label,
                (string) $enumClass,
                $value->enumClass,
            ));
        }

        return $value;
    }

    private function fieldModelValue(
        FieldAccessExpression $expression,
        mixed $raw,
    ): BigInteger|bool|EnumValue|ValueObjectValue {
        if ($expression->type === ExpressionType::Integer) {
            if (! is_int($raw)) {
                throw new InvalidArgumentException(
                    "Mapped field ->{$expression->fieldName} requires an int value, got " . get_debug_type($raw) . '.',
                );
            }

            return BigInteger::fromInt($raw);
        }

        if ($expression->type === ExpressionType::Boolean) {
            if (! is_bool($raw)) {
                throw new InvalidArgumentException(
                    "Mapped field ->{$expression->fieldName} requires a bool value, got " . get_debug_type($raw) . '.',
                );
            }

            return $raw;
        }

        if ($expression->type === ExpressionType::Enum) {
            if ($raw instanceof \UnitEnum && $raw::class === $expression->enumClass) {
                return new EnumValue($raw::class, $raw->name);
            }

            if ($raw instanceof EnumValue && $raw->enumClass === $expression->enumClass) {
                return $raw;
            }

            throw new InvalidArgumentException(
                "Mapped field ->{$expression->fieldName} requires an enum case of " . (string) $expression->enumClass . '.',
            );
        }

        if (! $raw instanceof ValueObjectValue) {
            throw new InvalidArgumentException(
                "Mapped field ->{$expression->fieldName} requires a mapped value object.",
            );
        }

        if ($expression->valueObjectClass !== null
            && strcasecmp($raw->mapping->class, $expression->valueObjectClass) !== 0) {
            throw new InvalidArgumentException(
                "Mapped field ->{$expression->fieldName} requires value object {$expression->valueObjectClass}, got {$raw->mapping->class}.",
            );
        }

        return $raw;
    }

    /**
     * @param  array<string, BigInteger|bool|EnumValue|ValueObjectValue>  $environment
     * @param  (Closure(MethodCallExpression, list<BigInteger|bool|EnumValue|ValueObjectValue>): (BigInteger|bool|EnumValue|ValueObjectValue))|null  $methodCall
     */
    private function evaluateBinary(BinaryExpression $expression, array $environment, ?Closure $methodCall): BigInteger|bool
    {
        if ($expression->operator === BinaryOperator::And) {
            $left = $this->evaluateExpression($expression->left, $environment, $methodCall);
            $right = $this->evaluateExpression($expression->right, $environment, $methodCall);

            if (! is_bool($left) || ! is_bool($right)) {
                throw new InvalidArgumentException('Conjunction requires Boolean operands.');
            }

            return $left && $right;
        }

        if ($expression->operator === BinaryOperator::Multiply
            && ! $expression->left instanceof IntegerLiteral
            && ! $expression->right instanceof IntegerLiteral) {
            throw new InvalidArgumentException(
                'Multiplication is supported only when one operand is an integer literal constant.',
            );
        }

        $left = $this->evaluateExpression($expression->left, $environment, $methodCall);
        $right = $this->evaluateExpression($expression->right, $environment, $methodCall);

        if ($left instanceof EnumValue || $right instanceof EnumValue) {
            if (! $left instanceof EnumValue || ! $right instanceof EnumValue) {
                throw new InvalidArgumentException("Operator {$expression->operator->value} requires matching enum operands.");
            }

            if ($left->enumClass !== $right->enumClass) {
                throw new InvalidArgumentException(sprintf(
                    'Operator %s cannot compare strict enum identities %s and %s.',
                    $expression->operator->value,
                    $left->enumClass,
                    $right->enumClass,
                ));
            }

            return match ($expression->operator) {
                BinaryOperator::Equal => $left->equals($right),
                BinaryOperator::NotEqual => ! $left->equals($right),
                default => throw new InvalidArgumentException("Unsupported enum operator {$expression->operator->value}."),
            };
        }

        if (is_bool($left) || is_bool($right)) {
            if (! is_bool($left) || ! is_bool($right)) {
                throw new InvalidArgumentException("Operator {$expression->operator->value} requires Boolean operands.");
            }

            return match ($expression->operator) {
                BinaryOperator::Equal => $left === $right,
                BinaryOperator::NotEqual => $left !== $right,
                default => throw new InvalidArgumentException("Unsupported Boolean operator {$expression->operator->value}."),
            };
        }

        if (! $left instanceof BigInteger || ! $right instanceof BigInteger) {
            throw new InvalidArgumentException("Operator {$expression->operator->value} requires integer operands.");
        }

        return self::evaluateIntegerOperator($expression->operator, $left, $right);
    }

    private static function evaluateIntegerOperator(BinaryOperator $operator, BigInteger $left, BigInteger $right): BigInteger|bool
    {
        return match ($operator) {
            BinaryOperator::Add => $left->add($right),
            BinaryOperator::Subtract => $left->subtract($right),
            BinaryOperator::Multiply => $left->multiply($right),
            BinaryOperator::LessThan => $left->compareTo($right) < 0,
            BinaryOperator::LessOrEqual => $left->compareTo($right) <= 0,
            BinaryOperator::GreaterThan => $left->compareTo($right) > 0,
            BinaryOperator::GreaterOrEqual => $left->compareTo($right) >= 0,
            BinaryOperator::Equal => $left->equals($right),
            BinaryOperator::NotEqual => ! $left->equals($right),
            default => throw new InvalidArgumentException("Unsupported operator {$operator->value}."),
        };
    }

    /**
     * @param  array<string, BigInteger|bool|EnumValue|ValueObjectValue>  $environment
     * @param  (Closure(MethodCallExpression, list<BigInteger|bool|EnumValue|ValueObjectValue>): (BigInteger|bool|EnumValue|ValueObjectValue))|null  $methodCall
     */
    private function evaluateBoolean(Expression $expression, array $environment, ?Closure $methodCall = null): bool
    {
        $value = $this->evaluateExpression($expression, $environment, $methodCall);

        if (! is_bool($value)) {
            throw new InvalidArgumentException('Expected a Boolean expression during semantics replay.');
        }

        return $value;
    }

    private static function normalizeValue(VariableBinding $binding, mixed $value): BigInteger|bool|EnumValue|ValueObjectValue
    {
        if ($binding->type === ExpressionType::Boolean) {
            if (! is_bool($value)) {
                throw new InvalidArgumentException("Assignment for Boolean variable {$binding->name} must be a bool.");
            }

            return $value;
        }

        if ($binding->type === ExpressionType::Enum) {
            $case = null;

            if ($value instanceof EnumValue) {
                $case = $value;
            } elseif ($value instanceof \UnitEnum) {
                $case = new EnumValue($value::class, $value->name);
            } elseif (is_string($value) && str_contains($value, '::')) {
                [$class, $name] = explode('::', $value, 2);
                $case = new EnumValue($class, $name);
            }

            if (! $case instanceof EnumValue || $case->enumClass !== $binding->enumClass) {
                throw new InvalidArgumentException(sprintf(
                    'Assignment for enum variable %s must be a case of %s.',
                    $binding->name,
                    (string) $binding->enumClass,
                ));
            }

            return $case;
        }

        if ($binding->type === ExpressionType::ValueObject) {
            if (! $value instanceof ValueObjectValue) {
                throw new InvalidArgumentException(
                    "Assignment for value-object variable {$binding->name} must be a mapped value-object value.",
                );
            }

            if ($binding->valueObjectClass !== null
                && strcasecmp($value->mapping->class, $binding->valueObjectClass) !== 0) {
                throw new InvalidArgumentException(sprintf(
                    'Assignment for value-object variable %s must be %s, got %s.',
                    $binding->name,
                    $binding->valueObjectClass,
                    $value->mapping->class,
                ));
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
