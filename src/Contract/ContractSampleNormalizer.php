<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use InvalidArgumentException;
use Pest\Formal\Domain\EnumValue;
use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\ExpressionType;

/**
 * Strict normalization of concrete contract sample inputs to runtime PHP
 * values (int, bool and actual enum cases).
 *
 * @internal
 */
final class ContractSampleNormalizer
{
    /**
     * @return array<string, int|bool|\UnitEnum>
     */
    public static function normalize(MethodContract $contract, mixed $sample): array
    {
        if (! is_array($sample)) {
            throw new InvalidArgumentException('Sample must be an associative array of parameter assignments.');
        }

        $known = [];

        foreach ($contract->parameters as $parameter) {
            $known[$parameter->name] = true;

            if (! array_key_exists($parameter->name, $sample)) {
                throw new InvalidArgumentException("Sample is missing assignment for parameter \${$parameter->name}.");
            }
        }

        foreach (array_keys($sample) as $name) {
            if (! is_string($name) || ! isset($known[$name])) {
                throw new InvalidArgumentException('Sample contains unknown parameter: ' . (string) $name);
            }
        }

        $normalized = [];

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

    /**
     * @param  array<array-key, mixed>  $assignments
     * @return array<string, int|bool|string>
     */
    public static function printableAssignments(array $assignments): array
    {
        $printable = [];

        foreach ($assignments as $name => $value) {
            if (is_int($value) || is_bool($value)) {
                $printable[(string) $name] = $value;
            } elseif ($value instanceof \UnitEnum) {
                $printable[(string) $name] = $value::class . '::' . $value->name;
            } elseif ($value instanceof EnumValue) {
                $printable[(string) $name] = $value->describe();
            } elseif ($value instanceof BigInteger) {
                $printable[(string) $name] = $value->toDecimal();
            } else {
                $printable[(string) $name] = get_debug_type($value);
            }
        }

        return $printable;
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

        if ($value === null) {
            return 'null';
        }

        if (is_float($value)) {
            return var_export($value, true);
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
