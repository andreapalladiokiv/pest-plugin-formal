<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

/**
 * @api
 */
final class VariableEnvironment
{
    /** @var array<string, VariableBinding> */
    private array $bindings = [];

    /**
     * @param  iterable<VariableBinding>  $bindings
     */
    public function __construct(iterable $bindings = [])
    {
        foreach ($bindings as $binding) {
            if (isset($this->bindings[$binding->name])) {
                throw new DuplicateBindingException("Duplicate variable binding: {$binding->name}");
            }

            $this->bindings[$binding->name] = $binding;
        }
    }

    public function has(string $name): bool
    {
        return isset($this->bindings[$name]);
    }

    public function typeOf(string $name): ExpressionType
    {
        return $this->binding($name)->type;
    }

    public function binding(string $name): VariableBinding
    {
        if (! isset($this->bindings[$name])) {
            throw new UnknownVariableException("Unknown variable: {$name}");
        }

        return $this->bindings[$name];
    }

    public function enumClassOf(string $name): ?string
    {
        return $this->binding($name)->enumClass;
    }

    public function valueObjectClassOf(string $name): ?string
    {
        return $this->binding($name)->valueObjectClass;
    }

    public function reference(string $name, ?SourceSpan $span = null): VariableReference
    {
        $binding = $this->binding($name);

        return new VariableReference($name, $binding->type, $span, $binding->enumClass, $binding->valueObjectClass);
    }

    /**
     * @return array<string, VariableBinding>
     */
    public function bindings(): array
    {
        return $this->bindings;
    }

    /**
     * Validates that every variable reference is bound and has the declared
     * type, and returns the inferred expression type.
     */
    public function check(Expression $expression): ExpressionType
    {
        if ($expression instanceof VariableReference) {
            if (! isset($this->bindings[$expression->name])) {
                $location = $expression->span() !== null ? $expression->span()->format() . ': ' : '';
                throw new UnknownVariableException("{$location}Unknown variable: {$expression->name}");
            }

            $declared = $this->bindings[$expression->name];

            if ($declared->type !== $expression->type) {
                $location = $expression->span() !== null ? $expression->span()->format() . ': ' : '';
                throw new ExpressionTypeException(sprintf(
                    '%sVariable %s has type %s, not %s.',
                    $location,
                    $expression->name,
                    $declared->describeType(),
                    $expression->type->value,
                ));
            }

            if ($declared->type === ExpressionType::Enum && $declared->enumClass !== $expression->enumClass) {
                $location = $expression->span() !== null ? $expression->span()->format() . ': ' : '';
                throw new ExpressionTypeException(sprintf(
                    '%sVariable %s has enum type %s, not %s.',
                    $location,
                    $expression->name,
                    (string) $declared->enumClass,
                    (string) $expression->enumClass,
                ));
            }

            if ($declared->type === ExpressionType::ValueObject
                && strcasecmp((string) $declared->valueObjectClass, (string) $expression->valueObjectClass) !== 0) {
                $location = $expression->span() !== null ? $expression->span()->format() . ': ' : '';
                throw new ExpressionTypeException(sprintf(
                    '%sVariable %s has value-object type %s, not %s.',
                    $location,
                    $expression->name,
                    (string) $declared->valueObjectClass,
                    (string) $expression->valueObjectClass,
                ));
            }

            return $declared->type;
        }

        if ($expression instanceof \Pest\Formal\Expression\ThisExpression) {
            if ($expression->type === ExpressionType::Enum && $expression->enumClass !== null && ! enum_exists($expression->enumClass)) {
                throw new ExpressionTypeException("Unknown enum class: {$expression->enumClass}.");
            }

            return $expression->type;
        }

        if ($expression instanceof ResultExpression) {
            if ($expression->type === ExpressionType::Enum && $expression->enumClass !== null && ! enum_exists($expression->enumClass)) {
                throw new ExpressionTypeException("Unknown enum class: {$expression->enumClass}.");
            }

            return $expression->type;
        }

        if ($expression instanceof MethodCallExpression) {
            foreach ($expression->arguments as $argument) {
                $this->check($argument);
            }

            if ($expression->type === ExpressionType::Enum && $expression->enumClass !== null && ! enum_exists($expression->enumClass)) {
                throw new ExpressionTypeException("Unknown enum class: {$expression->enumClass}.");
            }

            return $expression->type;
        }

        if ($expression instanceof FieldAccessExpression) {
            $baseType = $this->check($expression->object);

            if ($baseType !== ExpressionType::ValueObject) {
                throw new ExpressionTypeException(
                    "Field access ->{$expression->fieldName} requires a value object, got {$baseType->value}.",
                );
            }

            if ($expression->type === ExpressionType::Enum && $expression->enumClass !== null && ! enum_exists($expression->enumClass)) {
                throw new ExpressionTypeException("Unknown enum class: {$expression->enumClass}.");
            }

            return $expression->type;
        }

        if ($expression instanceof EnumCaseReference) {
            if (! enum_exists($expression->enumClass)) {
                throw new ExpressionTypeException("Unknown enum class: {$expression->enumClass}.");
            }

            $enum = \Pest\Formal\Domain\FiniteEnum::fromClass($expression->enumClass);

            if (! $enum->hasCase($expression->caseName)) {
                $location = $expression->span() !== null ? $expression->span()->format() . ': ' : '';
                throw new ExpressionTypeException(
                    "{$location}Unknown enum case {$expression->enumClass}::{$expression->caseName}; declared cases: "
                    . implode(', ', $enum->caseNames()) . '.',
                );
            }

            return ExpressionType::Enum;
        }

        if ($expression instanceof BinaryExpression) {
            $left = $this->check($expression->left);
            $right = $this->check($expression->right);

            if (! $expression->operator->accepts($left, $right)) {
                $location = $expression->span() !== null ? $expression->span()->format() . ': ' : '';
                throw new ExpressionTypeException(sprintf(
                    '%sOperator %s cannot combine %s and %s.',
                    $location,
                    $expression->operator->value,
                    ExpressionDescriptions::describe($expression->left),
                    ExpressionDescriptions::describe($expression->right),
                ));
            }

            if (in_array($expression->operator, [BinaryOperator::Equal, BinaryOperator::NotEqual], true)
                && $left === ExpressionType::Enum) {
                $leftEnum = ExpressionDescriptions::enumClass($expression->left);
                $rightEnum = ExpressionDescriptions::enumClass($expression->right);

                if ($leftEnum !== $rightEnum) {
                    $location = $expression->span() !== null ? $expression->span()->format() . ': ' : '';
                    throw new ExpressionTypeException(sprintf(
                        '%sOperator %s cannot compare strict enum identities %s and %s.',
                        $location,
                        $expression->operator->value,
                        (string) $leftEnum,
                        (string) $rightEnum,
                    ));
                }
            }

            return $expression->operator->resultType();
        }

        if ($expression instanceof MatchExpression) {
            $this->check($expression->subject);
            $subjectClass = ExpressionDescriptions::enumClass($expression->subject);
            $seen = [];

            foreach ($expression->arms as $arm) {
                foreach ($arm->cases as $case) {
                    if ($case->enumClass !== $subjectClass) {
                        $location = $case->span !== null ? $case->span->format() . ': ' : '';
                        throw new ExpressionTypeException(
                            "{$location}Match arm case {$case->label()} does not belong to enum {$subjectClass}.",
                        );
                    }

                    if (isset($seen[$case->caseName])) {
                        $location = $case->span !== null ? $case->span->format() . ': ' : '';
                        throw new ExpressionTypeException(
                            "{$location}Duplicate match arm for {$case->label()}.",
                        );
                    }

                    $seen[$case->caseName] = true;
                }

                $this->check($arm->result);
            }

            $enum = \Pest\Formal\Domain\FiniteEnum::fromClass($subjectClass);

            foreach ($enum->cases as $case) {
                if (! isset($seen[$case->name])) {
                    $location = $expression->span->format() . ': ';
                    throw new ExpressionTypeException(
                        "{$location}Match expression on {$enum->class} is not exhaustive; missing case {$case->describe()}.",
                    );
                }
            }

            return $expression->type();
        }

        return $expression->type();
    }
}
