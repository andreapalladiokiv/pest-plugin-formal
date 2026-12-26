<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use InvalidArgumentException;
use Pest\Formal\Domain\DomainDefinitionException;
use Pest\Formal\Domain\EnumValue;
use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Domain\MappedTypeKind;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Domain\ValueObjectValue;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\ExpressionType;

/**
 * Strict normalization of concrete contract sample inputs to runtime PHP
 * values (int, bool, actual enum cases and structural mapped value objects).
 *
 * @internal
 */
final class ContractSampleNormalizer
{
    /**
     * @return array<string, int|bool|\UnitEnum|ValueObjectValue>
     */
    public static function normalize(
        MethodContract $contract,
        mixed $sample,
        ?ValueObjectMappingRegistry $registry = null,
    ): array {
        if (! is_array($sample)) {
            throw new InvalidArgumentException('Sample must be an associative array of parameter assignments.');
        }

        $receiver = ContractReceiver::forContract($contract, $registry);
        $known = [];

        foreach ($contract->parameters as $parameter) {
            $known[$parameter->name] = true;

            if (! array_key_exists($parameter->name, $sample)) {
                throw new InvalidArgumentException("Sample is missing assignment for parameter \${$parameter->name}.");
            }
        }

        $receiverKey = $receiver?->sampleKey();

        if ($receiverKey !== null) {
            $known[$receiverKey] = true;
        }

        foreach (array_keys($sample) as $name) {
            if (! is_string($name) || ! isset($known[$name])) {
                throw new InvalidArgumentException('Sample contains unknown parameter: ' . (string) $name);
            }
        }

        $normalized = [];

        if ($receiver !== null && $receiverKey !== null) {
            if (array_key_exists($receiverKey, $sample)) {
                $normalized[$receiverKey] = $receiver->toModelValue($sample[$receiverKey], $registry);
            } elseif ($receiver->isNontrivial()) {
                throw new InvalidArgumentException('Sample is missing assignment for receiver $this.');
            } else {
                $normalized[$receiverKey] = $receiver->toModelValue([], $registry);
            }
        }

        foreach ($contract->parameters as $parameter) {
            $value = $sample[$parameter->name];

            if ($parameter->type === ExpressionType::Integer) {
                $normalized[$parameter->name] = self::normalizeInteger($value, $parameter->name);

                continue;
            }

            if ($parameter->type === ExpressionType::Boolean) {
                if (! is_bool($value)) {
                    throw new InvalidArgumentException("Sample parameter \${$parameter->name} must be a bool.");
                }

                $normalized[$parameter->name] = $value;

                continue;
            }

            if ($parameter->type === ExpressionType::ValueObject) {
                $normalized[$parameter->name] = self::normalizeValueObject(
                    (string) $parameter->valueObjectClass,
                    $value,
                    $registry,
                    "Sample parameter \${$parameter->name}",
                );

                continue;
            }

            $normalized[$parameter->name] = self::normalizeEnum($value, (string) $parameter->enumClass, "Sample parameter \${$parameter->name}");
        }

        return $normalized;
    }

    public static function normalizeInteger(mixed $value, string $parameterName): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            try {
                return BigInteger::fromDecimal($value)->toInt($parameterName);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException("Sample parameter \${$parameterName}: " . $exception->getMessage(), 0, $exception);
            }
        }

        throw new InvalidArgumentException("Sample parameter \${$parameterName} must be an integer or decimal string.");
    }

    public static function normalizeEnum(mixed $value, string $enumClass, string $label): \UnitEnum
    {
        $expected = FiniteEnum::fromClass($enumClass)->class;

        if ($value instanceof EnumValue) {
            if ($value->enumClass !== $expected) {
                throw new InvalidArgumentException(
                    "{$label} must be a case of enum {$expected}, got enum {$value->enumClass}.",
                );
            }

            return self::enumCaseByName($expected, $value->caseName, $label);
        }

        if ($value instanceof \UnitEnum) {
            if ($value::class !== $expected) {
                throw new InvalidArgumentException(sprintf(
                    '%s must be a case of enum %s, got enum %s.',
                    $label,
                    $expected,
                    $value::class,
                ));
            }

            return self::enumCaseByName($expected, $value->name, $label);
        }

        if (is_string($value) && str_contains($value, '::')) {
            [$class, $case] = explode('::', $value, 2);
            $class = ltrim(trim($class), '\\');

            if (strcasecmp($class, $expected) !== 0) {
                throw new InvalidArgumentException(
                    "{$label} must be a case of enum {$expected}, got {$value}.",
                );
            }

            return self::enumCaseByName($expected, trim($case), $label);
        }

        throw new InvalidArgumentException(
            "{$label} must be a case of enum {$expected} with strict case identity, got " . get_debug_type($value) . '.',
        );
    }

    public static function normalizeValueObject(
        string $class,
        mixed $value,
        ?ValueObjectMappingRegistry $registry,
        string $label,
    ): ValueObjectValue {
        $mapping = $registry?->mapping($class) ?? ContractValueObjects::syntheticMapping($class);

        if ($mapping === null) {
            if ($registry === null) {
                throw new InvalidArgumentException("{$label}: value-object type {$class} requires an explicit ValueObjectMappingRegistry.");
            }

            try {
                $mapping = $registry->require($class);
            } catch (DomainDefinitionException $exception) {
                throw new InvalidArgumentException("{$label}: {$exception->getMessage()}", 0, $exception);
            }
        }

        if ($value instanceof ValueObjectValue) {
            if (strcasecmp($value->mapping->class, $mapping->class) !== 0) {
                throw new InvalidArgumentException(
                    "{$label} must be a value object {$mapping->class}, got {$value->mapping->class}.",
                );
            }

            $fields = [];

            foreach ($mapping->fields as $field) {
                if (! array_key_exists($field->name, $value->fields)) {
                    throw new InvalidArgumentException("{$label} is missing mapped field {$field->name}.");
                }

                $fields[$field->name] = $value->fields[$field->name];
            }

            $value = $fields;
        } elseif (is_object($value) && is_a($value, $mapping->class)) {
            try {
                return ValueObjectValue::fromObject(
                    $value,
                    $registry ?? new ValueObjectMappingRegistry(),
                    $mapping,
                );
            } catch (DomainDefinitionException $exception) {
                throw new InvalidArgumentException("{$label}: {$exception->getMessage()}", 0, $exception);
            }
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException(
                "{$label} must be an instance of {$mapping->class} or an associative array of mapped fields, got "
                . get_debug_type($value) . '.',
            );
        }

        foreach (array_keys($value) as $name) {
            if (! is_string($name) || ! $mapping->hasField($name)) {
                throw new InvalidArgumentException(
                    "{$label} contains unknown field {$name} for mapped value object {$mapping->class}; mapped fields: "
                    . implode(', ', $mapping->fieldNames()) . '.',
                );
            }
        }

        $normalizedFields = [];

        foreach ($mapping->fields as $field) {
            if (! array_key_exists($field->name, $value)) {
                throw new InvalidArgumentException("{$label} is missing mapped field {$field->name} for {$mapping->class}.");
            }

            $normalizedFields[$field->name] = self::normalizeMappedField(
                $field->type->kind,
                $field->type->className,
                $value[$field->name],
                $registry,
                "{$label}.{$field->name}",
            );
        }

        try {
            return ValueObjectValue::of($mapping, $normalizedFields, $registry);
        } catch (DomainDefinitionException $exception) {
            throw new InvalidArgumentException("{$label}: {$exception->getMessage()}", 0, $exception);
        }
    }

    private static function normalizeMappedField(
        MappedTypeKind $kind,
        ?string $className,
        mixed $value,
        ?ValueObjectMappingRegistry $registry,
        string $label,
    ): mixed {
        return match ($kind) {
            MappedTypeKind::Integer => self::normalizeInteger($value, $label),
            MappedTypeKind::Boolean => is_bool($value)
                ? $value
                : throw new InvalidArgumentException("{$label} must be a bool."),
            MappedTypeKind::Enum => self::normalizeEnum($value, (string) $className, $label),
            MappedTypeKind::ValueObject => self::normalizeValueObject((string) $className, $value, $registry, $label),
        };
    }

    /**
     * @param  array<array-key, mixed>  $assignments
     * @return array<string, mixed>
     */
    public static function printableAssignments(array $assignments): array
    {
        $printable = [];

        foreach ($assignments as $name => $value) {
            $printable[(string) $name] = self::printableAssignmentValue($value);
        }

        return $printable;
    }

    private static function printableAssignmentValue(mixed $value): mixed
    {
        if (is_int($value) || is_bool($value)) {
            return $value;
        }

        if ($value instanceof \UnitEnum) {
            return $value::class . '::' . $value->name;
        }

        if ($value instanceof EnumValue) {
            return $value->describe();
        }

        if ($value instanceof BigInteger) {
            return $value->toDecimal();
        }

        if ($value instanceof ValueObjectValue) {
            $fields = [];

            foreach ($value->mapping->fields as $field) {
                $fields[$field->name] = self::printableAssignmentValue($value->fields[$field->name] ?? null);
            }

            return $fields;
        }

        if (is_array($value)) {
            $result = [];

            foreach ($value as $key => $item) {
                $result[$key] = self::printableAssignmentValue($item);
            }

            return $result;
        }

        return get_debug_type($value);
    }

    public static function printable(mixed $value): string
    {
        if (is_int($value) || is_bool($value) || is_string($value)) {
            return var_export($value, true);
        }

        if ($value instanceof \UnitEnum) {
            return $value::class . '::' . $value->name;
        }

        if ($value instanceof EnumValue) {
            return $value->describe();
        }

        if ($value instanceof BigInteger) {
            return $value->toDecimal();
        }

        if ($value instanceof ValueObjectValue) {
            $parts = [];

            foreach ($value->mapping->fields as $field) {
                $parts[] = $field->name . ': ' . self::printable($value->fields[$field->name] ?? null);
            }

            return $value->mapping->class . '{' . implode(', ', $parts) . '}';
        }

        if ($value === null) {
            return 'null';
        }

        if (is_float($value)) {
            return var_export($value, true);
        }

        if (is_array($value)) {
            $parts = [];

            foreach ($value as $key => $item) {
                $parts[] = (is_int($key) ? '' : $key . ': ') . self::printable($item);
            }

            return '[' . implode(', ', $parts) . ']';
        }

        return get_debug_type($value);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    public static function printableValues(array $values): array
    {
        $printable = [];

        foreach ($values as $value) {
            $printable[] = self::printable($value);
        }

        return $printable;
    }

    private static function enumCaseByName(string $class, string $caseName, string $label): \UnitEnum
    {
        $enum = FiniteEnum::fromClass($class);

        if (! $enum->hasCase($caseName)) {
            throw new InvalidArgumentException(
                "{$label}: unknown case {$class}::{$caseName}; declared cases: " . implode(', ', $enum->caseNames()) . '.',
            );
        }

        foreach ($class::cases() as $case) {
            if ($case->name === $caseName) {
                return $case;
            }
        }

        throw new InvalidArgumentException("{$label}: case {$class}::{$caseName} is not loaded.");
    }
}
