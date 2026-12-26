<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

/**
 * Structural equality for explicitly mapped immutable value objects. Equality
 * compares mapped fields recursively and never relies on PHP object identity.
  * @api
  */
final readonly class ValueObjectSemantics
{
    public function __construct(
        public ValueObjectMappingRegistry $registry,
    ) {
        $this->registry->validate();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function value(ValueObjectMapping $mapping, array $values): ValueObjectValue
    {
        return ValueObjectValue::of($mapping, $values, $this->registry);
    }

    public function fromObject(object $value): ValueObjectValue
    {
        if ($value instanceof ValueObjectValue) {
            return $value;
        }

        return ValueObjectValue::fromObject($value, $this->registry);
    }

    /**
     * Builds a runtime PHP object from a structural value through the mapping
     * factory or constructor, recursively for nested value objects.
     */
    public function toObject(ValueObjectValue $value): object
    {
        return $value->toObject($this->registry);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public function object(ValueObjectMapping $mapping, array $fields): object
    {
        return $this->value($mapping, $fields)->toObject($this->registry);
    }

    public function equals(object $left, object $right): bool
    {
        $leftValue = $this->fromObject($left);
        $rightValue = $this->fromObject($right);

        return $leftValue->equals($rightValue, $this->registry);
    }
}
