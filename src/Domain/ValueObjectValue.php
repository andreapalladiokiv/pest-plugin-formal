<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use Pest\Formal\Expression\BigInteger;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;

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
                    . implode(', ', $mapping->fieldNames()) . '.',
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
                "Expected object of mapped value-object class {$mapping->class}, got " . $object::class . ".",
            );
        }

        $reflection = new ReflectionClass($object);
        $values = [];

        foreach ($mapping->fields as $field) {
            if ($field->accessor !== null) {
                $accessor = $field->accessor;

                if (! $reflection->hasMethod($accessor)) {
                    throw new DomainDefinitionException(
                        $mapping->span,
                        "Mapped field {$field->name} on {$mapping->class} refers to unknown accessor method {$accessor}().",
                    );
                }

                $method = $reflection->getMethod($accessor);

                if (! $method->isPublic() || $method->getNumberOfRequiredParameters() > 0) {
                    throw new DomainDefinitionException(
                        $mapping->span,
                        "Accessor method {$accessor}() for mapped field {$field->name} on {$mapping->class} must be a public method with no required parameters.",
                    );
                }

                $values[$field->name] = self::normalizeReadValue($field, $method->invoke($object), $mapping);

                continue;
            }

            $property = self::findProperty($reflection, $field->property, $field->propertyClass);

            if ($property === null) {
                throw new DomainDefinitionException(
                    $mapping->span,
                    "Mapped field {$field->name} on {$mapping->class} refers to unknown property \${$field->property} and no accessor method.",
                );
            }

            $property->setAccessible(true);
            $values[$field->name] = self::normalizeReadValue($field, $property->getValue($object), $mapping);
        }

        return self::of($mapping, $values, $registry);
    }

    /**
     * Builds the runtime PHP object from this structural value through the
     * mapping's factory or the mapped class constructor.
     */
    public function toObject(?ValueObjectMappingRegistry $registry = null): object
    {
        $values = [];

        foreach ($this->mapping->fields as $field) {
            if (! array_key_exists($field->name, $this->fields)) {
                throw new DomainDefinitionException(
                    $field->span,
                    "Missing mapped field {$field->name} for value object {$this->mapping->class}.",
                );
            }

            $value = $this->fields[$field->name];

            if ($field->type->kind === MappedTypeKind::ValueObject) {
                $targetClass = (string) $field->type->className;

                if ($value instanceof self) {
                    if (strcasecmp($value->mapping->class, $targetClass) !== 0) {
                        throw new DomainDefinitionException(
                            $field->span,
                            "Field {$field->name} on {$this->mapping->class} expects value object {$targetClass}, got {$value->mapping->class}.",
                        );
                    }

                    $values[$field->name] = $value->toObject($registry);

                    continue;
                }

                if (is_object($value) && is_a($value, $targetClass)) {
                    $values[$field->name] = $value;

                    continue;
                }

                throw new DomainDefinitionException(
                    $field->span,
                    "Field {$field->name} on {$this->mapping->class} expects mapped value object {$targetClass}; got "
                    . get_debug_type($value) . ' without implicit conversion.',
                );
            }

            $values[$field->name] = $value;
        }

        if ($this->mapping->factoryClosure !== null) {
            $function = new ReflectionFunction($this->mapping->factoryClosure);
            $ordered = $this->orderedFactoryArguments($function->getParameters(), $values);
            $object = ($this->mapping->factoryClosure)(...$ordered);
        } elseif ($this->mapping->factoryMethod !== null) {
            $factory = [$this->mapping->class, $this->mapping->factoryMethod];

            if (! is_callable($factory)) {
                throw new DomainDefinitionException(
                    $this->mapping->span,
                    "Factory method {$this->mapping->class}::{$this->mapping->factoryMethod}() is not callable.",
                );
            }

            $method = new ReflectionMethod($this->mapping->class, $this->mapping->factoryMethod);
            $ordered = $this->orderedFactoryArguments($method->getParameters(), $values);
            $object = \Closure::fromCallable($factory)(...$ordered);
        } else {
            /** @var class-string $class */
            $class = $this->mapping->class;
            $reflection = new ReflectionClass($class);
            $constructor = $reflection->getConstructor();

            if ($constructor === null) {
                $object = $reflection->newInstanceWithoutConstructor();

                foreach ($this->mapping->fields as $field) {
                    $property = self::findProperty($reflection, $field->property, $field->propertyClass);

                    if ($property === null) {
                        throw new DomainDefinitionException(
                            $this->mapping->span,
                            "Mapped field {$field->name} on {$this->mapping->class} refers to unknown property \${$field->property}.",
                        );
                    }

                    $property->setAccessible(true);

                    if ($property->isReadOnly() && $property->isInitialized($object)) {
                        continue;
                    }

                    $propertyType = $property->getType();
                    $property->setValue(
                        $object,
                        self::valueForPhpType($field, $values[$field->name], $propertyType),
                    );
                }
            } else {
                $byProperty = [];
                $fieldByProperty = [];

                foreach ($this->mapping->fields as $field) {
                    $byProperty[$field->property] = $values[$field->name];
                    $fieldByProperty[$field->property] = $field;
                }

                $arguments = [];

                foreach ($constructor->getParameters() as $parameter) {
                    $name = $parameter->getName();

                    if (! array_key_exists($name, $byProperty)) {
                        if ($parameter->isDefaultValueAvailable()) {
                            $arguments[] = $parameter->getDefaultValue();

                            continue;
                        }

                        throw new DomainDefinitionException(
                            $this->mapping->span,
                            "Constructor parameter \${$name} of {$this->mapping->class} is not covered by the explicit value-object mapping.",
                        );
                    }

                    $field = $fieldByProperty[$name] ?? null;

                    if (! $field instanceof ValueObjectField) {
                        throw new DomainDefinitionException(
                            $this->mapping->span,
                            "Constructor parameter \${$name} of {$this->mapping->class} is not covered by the explicit value-object mapping.",
                        );
                    }

                    $arguments[] = self::valueForPhpType(
                        $field,
                        $byProperty[$name],
                        $parameter->getType(),
                    );
                }

                $object = $reflection->newInstanceArgs($arguments);
            }
        }

        if (! is_object($object) || ! is_a($object, $this->mapping->class)) {
            throw new DomainDefinitionException(
                $this->mapping->span,
                "Construction of mapped value object {$this->mapping->class} returned " . get_debug_type($object) . '.',
            );
        }

        return $object;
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
                $fields[$name] = $value::class . '::' . $value->name;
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


    /**
     * @param  ReflectionClass<object>  $reflection
     */
    private static function findProperty(ReflectionClass $reflection, string $name, ?string $declaringClass = null): ?ReflectionProperty
    {
        if ($declaringClass !== null && class_exists($declaringClass) && $reflection->getName() !== $declaringClass) {
            $candidate = new ReflectionClass($declaringClass);

            if ($candidate->hasProperty($name)) {
                return $candidate->getProperty($name);
            }
        }

        if ($reflection->hasProperty($name)) {
            return $reflection->getProperty($name);
        }

        for ($parent = $reflection->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
            if ($parent->hasProperty($name)) {
                return $parent->getProperty($name);
            }
        }

        return null;
    }

    private static function normalizeReadValue(
        ValueObjectField $field,
        mixed $value,
        ValueObjectMapping $mapping,
    ): mixed {
        if ($field->type->kind !== MappedTypeKind::Integer || ! is_string($value)) {
            return $value;
        }

        if (preg_match('/^-?(0|[1-9][0-9]*)$/', $value) !== 1 || $value === '-0') {
            throw new DomainDefinitionException(
                $field->span,
                "Field {$field->name} on {$mapping->class} returned non-canonical integer string "
                . var_export($value, true) . '; canonical decimal strings must match -?(0|[1-9][0-9]*).',
            );
        }

        try {
            return BigInteger::fromDecimal($value)->toInt($field->name);
        } catch (\InvalidArgumentException) {
            throw new DomainDefinitionException(
                $field->span,
                "Field {$field->name} on {$mapping->class} returned integer string outside PHP int range: {$value}.",
            );
        }
    }

    /**
     * @param  list<ReflectionParameter>  $parameters
     * @param  array<string, mixed>  $values
     * @return list<mixed>
     */
    private function orderedFactoryArguments(array $parameters, array $values): array
    {
        $ordered = [];

        foreach ($this->mapping->fields as $index => $field) {
            if (! array_key_exists($field->name, $values)) {
                throw new DomainDefinitionException(
                    $field->span,
                    "Missing mapped field {$field->name} for value object {$this->mapping->class}.",
                );
            }

            $parameter = $parameters[$index] ?? null;

            if (! $parameter instanceof ReflectionParameter) {
                throw new DomainDefinitionException(
                    $this->mapping->span,
                    "Factory for {$this->mapping->class} does not declare parameter #" . ($index + 1) . " for mapped field {$field->name}.",
                );
            }

            $ordered[] = self::valueForPhpType($field, $values[$field->name], $parameter->getType());
        }

        return $ordered;
    }

    private static function valueForPhpType(ValueObjectField $field, mixed $value, ?ReflectionType $type): mixed
    {
        if ($field->type->kind === MappedTypeKind::Integer && is_int($value) && self::typeRequiresString($type)) {
            return (string) $value;
        }

        return $value;
    }

    private static function typeRequiresString(?ReflectionType $type): bool
    {
        if ($type instanceof ReflectionNamedType) {
            return $type->getName() === 'string';
        }

        if ($type instanceof \ReflectionUnionType) {
            $names = [];

            foreach ($type->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType) {
                    $names[] = $member->getName();
                }
            }

            return in_array('string', $names, true) && ! in_array('int', $names, true);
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
                    . get_debug_type($value) . ' is rejected because implicit conversions outside the explicit mapping are not allowed.',
                ),
            MappedTypeKind::Boolean => is_bool($value)
                ? $value
                : throw new DomainDefinitionException(
                    $field->span,
                    "Field {$field->name} on {$mapping->class} expects bool strictly; got " . get_debug_type($value)
                    . ' (implicit conversions outside the mapping are rejected).',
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
            $constant = $enumClass . '::' . $value->caseName;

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
            . get_debug_type($value) . ' (backing scalars and implicit conversions outside the mapping are rejected).',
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

            $mapping = $registry->mapping($targetClass);

            if ($mapping === null) {
                $mapping = \Pest\Formal\Contract\ContractValueObjects::syntheticMapping($targetClass);
            }

            if ($mapping === null) {
                throw new DomainDefinitionException(
                    $field->span,
                    "Nested value object {$targetClass} for field {$field->name} requires an explicit mapping registry or a class with typed fields.",
                );
            }

            return self::fromObject($value, $registry, $mapping);
        }

        throw new DomainDefinitionException(
            $field->span,
            "Field {$field->name} on {$mapping->class} expects mapped value object {$targetClass}; got "
            . get_debug_type($value) . ' without implicit conversion.',
        );
    }
}
