<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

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
        if (! isset($this->bindings[$name])) {
            throw new UnknownVariableException("Unknown variable: {$name}");
        }

        return $this->bindings[$name]->type;
    }

    public function reference(string $name, ?SourceSpan $span = null): VariableReference
    {
        return new VariableReference($name, $this->typeOf($name), $span);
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
                $location = $expression->span() !== null ? $expression->span()->format().': ' : '';
                throw new UnknownVariableException("{$location}Unknown variable: {$expression->name}");
            }

            $declared = $this->bindings[$expression->name]->type;

            if ($declared !== $expression->type) {
                $location = $expression->span() !== null ? $expression->span()->format().': ' : '';
                throw new ExpressionTypeException(sprintf(
                    '%sVariable %s has type %s, not %s.',
                    $location,
                    $expression->name,
                    $declared->value,
                    $expression->type->value,
                ));
            }

            return $declared;
        }

        if ($expression instanceof BinaryExpression) {
            $left = $this->check($expression->left);
            $right = $this->check($expression->right);

            if (! $expression->operator->accepts($left, $right)) {
                $location = $expression->span() !== null ? $expression->span()->format().': ' : '';
                throw new ExpressionTypeException(sprintf(
                    '%sOperator %s cannot combine %s and %s.',
                    $location,
                    $expression->operator->value,
                    $left->value,
                    $right->value,
                ));
            }

            return $expression->operator->resultType();
        }

        return $expression->type();
    }
}
