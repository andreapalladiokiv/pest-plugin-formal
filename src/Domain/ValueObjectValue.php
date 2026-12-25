<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use Pest\Formal\Expression\SourceSpan;
use ReflectionClass;

/**
 * Structural representation of one explicitly mapped immutable value object.
 * Field values are validated strictly; object identity is never used for
 * equality.
  * @api
  */
final readonly class ValueObjectValue
{
    /**
     * @param  array<string, mixed>  $fields
     */
    public function __construct(
        public ValueObjectMapping $mapping,
        public array $fields,
    ) {}

    /**
     * @param  array<array-key, mixed>  $values
     */
    public static function of(
        ValueObjectMapping $mapping,
        array $values,
        ?ValueObjectMappingRegistry $registry = null,
    ): self {
        foreach (array_keys($values) as $name) {
            if (! $mapping->hasField((string) $name)) {
                throw new DomainDefinitionException(
                    $mapping->span,
                    "Unknown field {$name} for mapped value object {$mapping->class}; expected fields: "
                    .implode(', ', $mapping->fieldNames()).'.',
                );
            }
        }

        $normalized = [];

        foreach ($mapping->fields as $field) {
            if (! array_key_exists($field->name, $values)) {
                throw new DomainDefinitionException(
                    $field->span,
                    "Missing mapped field {$field->name} for value object {$mapping->class}.",
                );
            }

            $normalized[$field->name] = self::normalizeField($field, $mapping, $values[$field->name], $registry);
        }

        return new self($mapping, $normalized);
    }

    public static function fromObject(
        object $object,
        ValueObjectMappingRegistry $registry,
        ?ValueObjectMapping $mapping = null,
    ): self {
        $mapping ??= $registry->require($object::class);

        if (! is_a($object, $mapping->class)) {
            $registered = $registry->mapping($mapping->class);
            $span = $registered !== null ? $registered->span : $mapping->span;
            throw new DomainDefinitionException(
                $span,
                "Expected object of mapped value-object class {$mapping->class}, got ".$object::class.".",
            );
        }

        $reflection = new ReflectionClass($object);
        $values = [];

        foreach ($mapping->fields as $field) {
            $property = $reflection->getProperty($field->property);
            $property->setAccessible(true);
            $values[$field->name] = $property->getValue($object);
        }

        return self::of($mapping, $values, $registry);
    }

    public function get(string $field): mixed
    {
        if (! array_key_exists($field, $this->fields)) {
            throw new DomainDefinitionException($this->mapping->span, "Unknown mapped field {$field} on {$this->mapping->class}.");
        }

        return $this->fields[$field];
    }

    public function equals(self $other, ?ValueObjectMappingRegistry $registry = null): bool
    {
        if (strcasecmp($this->mapping->class, $other->mapping->class) !== 0) {
            return false;
        }

        foreach ($this->mapping->fields as $field) {
            $left = $this->fields[$field->name] ?? null;
            $right = $other->fields[$field->name] ?? null;

            $equal = match ($field->type->kind) {
                MappedTypeKind::Integer, MappedTypeKind::Boolean => $left === $right,
                MappedTypeKind::Enum => $left instanceof \UnitEnum
                    && $right instanceof \UnitEnum
                    && $left::class === $right::class
                    && $left->name === $right->name,
                MappedTypeKind::ValueObject => $this->compareNested($left, $right, $field, $registry),
            };

            if (! $equal) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $fields = [];

        foreach ($this->fields as $name => $value) {
            if ($value instanceof self) {
                $fields[$name] = $value->toArray();
            } elseif ($value instanceof \UnitEnum) {
                $fields[$name] = $value::class.'::'.$value->name;
            } else {
                $fields[$name] = $value;
            }
        }

        return [
            'class' => $this->mapping->class,
            'fields' => $fields,
        ];
    }

    private function compareNested(mixed $left, mixed $right, ValueObjectField $field, ?ValueObjectMappingRegistry $registry): bool
    {
        if ($left instanceof self && $right instanceof self) {
            return $left->equals($right, $registry);
        }

        if ($registry === null) {
            return false;
        }

        if (is_object($left) && is_object($right)) {
            $target = $field->type->className ?? '';

            if (! $registry->has($target)) {
                return false;
            }

            $leftValue = $left instanceof self ? $left : self::fromObject($left, $registry);
            $rightValue = $right instanceof self ? $right : self::fromObject($right, $registry);

            return $leftValue->equals($rightValue, $registry);
        }

        return false;
    }

    private static function normalizeField(
        ValueObjectField $field,
        ValueObjectMapping $mapping,
        mixed $value,
        ?ValueObjectMappingRegistry $registry,
    ): mixed {
        return match ($field->type->kind) {
            MappedTypeKind::Integer => is_int($value)
                ? $value
                : throw new DomainDefinitionException(
                    $field->span,
                    "Field {$field->name} on {$mapping->class} expects int minor units/values strictly; "
                    .get_debug_type($value).' is rejected because implicit conversions outside the explicit mapping are not allowed.',
                ),
            MappedTypeKind::Boolean => is_bool($value)
                ? $value
                : throw new DomainDefinitionException(
                    $field->span,
                    "Field {$field->name} on {$mapping->class} expects bool strictly; got ".get_debug_type($value)
                    .' (implicit conversions outside the mapping are rejected).',
                ),
            MappedTypeKind::Enum => self::normalizeEnum($field, $mapping, $value),
            MappedTypeKind::ValueObject => self::normalizeValueObject($field, $mapping, $value, $registry),
        };
    }

    private static function normalizeEnum(ValueObjectField $field, ValueObjectMapping $mapping, mixed $value): \UnitEnum
    {
        $enumClass = (string) $field->type->className;

        if ($value instanceof $enumClass) {
            /** @var \UnitEnum $value */
            return $value;
        }

        if ($value instanceof EnumValue && $value->enumClass === $enumClass) {
            $constant = $enumClass.'::'.$value->caseName;

            if (defined($constant)) {
                $case = constant($constant);

                if ($case instanceof \UnitEnum && $case instanceof $enumClass) {
                    return $case;
                }
            }
        }

        throw new DomainDefinitionException(
            $field->span,
            "Field {$field->name} on {$mapping->class} expects enum case {$enumClass} with strict case identity; got "
            .get_debug_type($value).' (backing scalars and implicit conversions outside the mapping are rejected).',
        );
    }

    private static function normalizeValueObject(
        ValueObjectField $field,
        ValueObjectMapping $mapping,
        mixed $value,
        ?ValueObjectMappingRegistry $registry,
    ): self {
        $targetClass = (string) $field->type->className;

        if ($value instanceof self) {
            if (strcasecmp($value->mapping->class, $targetClass) !== 0) {
                throw new DomainDefinitionException(
                    $field->span,
                    "Field {$field->name} on {$mapping->class} expects value object {$targetClass}, got {$value->mapping->class}.",
                );
            }

            return $value;
        }

        if (is_object($value) && is_a($value, $targetClass)) {
            if ($registry === null) {
                throw new DomainDefinitionException(
                    $field->span,
                    "Nested value object {$targetClass} for field {$field->name} requires an explicit mapping registry.",
                );
            }

            return self::fromObject($value, $registry);
        }

        throw new DomainDefinitionException(
            $field->span,
            "Field {$field->name} on {$mapping->class} expects mapped value object {$targetClass}; got "
            .get_debug_type($value).' without implicit conversion.',
        );
    }
}
