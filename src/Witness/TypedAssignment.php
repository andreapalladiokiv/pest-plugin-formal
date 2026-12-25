<?php

declare(strict_types=1);

namespace Pest\Formal\Witness;

use InvalidArgumentException;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\ExpressionType;

/**
 * One typed variable assignment in the portable witness format. Integer values
 * are encoded as canonical decimal JSON strings and decoded without floating
 * point, preserving the full signed 64-bit range losslessly. Enum values are
 * encoded as a versioned object naming the enum class and concrete case.
  * @api
  */
final readonly class TypedAssignment
{
    public const string ENUM_FORMAT = 'pest-formal-enum-case';

    public const int ENUM_VERSION = 1;

    public function __construct(
        public string $name,
        public ExpressionType $type,
        public int|bool|\UnitEnum $value,
    ) {
        if (trim($name) === '') {
            throw new InvalidWitnessException('Assignment name must not be empty.');
        }

        if ($type === ExpressionType::Integer && ! is_int($value)) {
            throw new InvalidWitnessException("Integer assignment {$name} must have an int value.");
        }

        if ($type === ExpressionType::Boolean && ! is_bool($value)) {
            throw new InvalidWitnessException("Boolean assignment {$name} must have a bool value.");
        }

        if ($type === ExpressionType::Enum) {
            if (! $value instanceof \UnitEnum || ! enum_exists($value::class)) {
                throw new InvalidWitnessException("Enum assignment {$name} must be an actual PHP enum case.");
            }

            $class = $value::class;
            $matched = false;

            foreach ($class::cases() as $case) {
                if ($case === $value) {
                    $matched = true;

                    break;
                }
            }

            if (! $matched) {
                throw new InvalidWitnessException("Enum assignment {$name} is not a declared case of {$class}.");
            }
        }
    }

    /**
     * @return array{name: string, type: string, value: string|bool|array{format: string, version: int, enumClass: string, case: string}}
     */
    public function toArray(): array
    {
        if ($this->type === ExpressionType::Integer) {
            if (! is_int($this->value)) {
                throw new InvalidWitnessException("Integer assignment {$this->name} is missing its int value.");
            }

            $value = (string) $this->value;
        } elseif ($this->type === ExpressionType::Boolean) {
            if (! is_bool($this->value)) {
                throw new InvalidWitnessException("Boolean assignment {$this->name} is missing its bool value.");
            }

            $value = $this->value;
        } else {
            if (! $this->value instanceof \UnitEnum) {
                throw new InvalidWitnessException("Enum assignment {$this->name} is missing its enum case.");
            }

            $value = [
                'format' => self::ENUM_FORMAT,
                'version' => self::ENUM_VERSION,
                'enumClass' => $this->value::class,
                'case' => $this->value->name,
            ];
        }

        return [
            'name' => $this->name,
            'type' => $this->type->value,
            'value' => $value,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'assignment'): self
    {
        foreach (['name', 'type', 'value'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidWitnessException("Missing {$field}.{$key}.");
            }
        }

        if (! is_string($data['name']) || trim($data['name']) === '') {
            throw new InvalidWitnessException("Field {$field}.name must be a non-empty string.");
        }

        if (! is_string($data['type'])) {
            throw new InvalidWitnessException("Field {$field}.type must be a string.");
        }

        $type = ExpressionType::tryFrom($data['type']) ?? throw new InvalidWitnessException("Unknown assignment type in {$field}.type: {$data['type']}");

        if ($type === ExpressionType::Boolean) {
            if (! is_bool($data['value'])) {
                throw new InvalidWitnessException("Field {$field}.value must be a JSON boolean for a Boolean assignment.");
            }

            return new self($data['name'], $type, $data['value']);
        }

        if ($type === ExpressionType::Enum) {
            return self::enumFromArray($data['name'], $data['value'], $field);
        }

        if (! is_string($data['value']) || preg_match('/^-?(?:0|[1-9][0-9]*)$/', $data['value']) !== 1) {
            throw new InvalidWitnessException("Field {$field}.value must be a canonical decimal string for an integer assignment.");
        }

        $big = BigInteger::fromDecimal($data['value']);

        if ($big->toDecimal() !== $data['value']) {
            throw new InvalidWitnessException("Field {$field}.value is not a canonical decimal integer: {$data['value']}");
        }

        try {
            $int = $big->toInt($field.'.value');
        } catch (\InvalidArgumentException $exception) {
            throw new InvalidWitnessException($exception->getMessage(), 0, $exception);
        }

        return new self($data['name'], $type, $int);
    }

    private static function enumFromArray(string $name, mixed $value, string $field): self
    {
        if (! is_array($value) || array_is_list($value) && $value !== []) {
            throw new InvalidWitnessException("Field {$field}.value must be a versioned enum-case object for an Enum assignment.");
        }

        $expectedKeys = ['format', 'version', 'enumClass', 'case'];
        $keys = array_keys($value);
        sort($keys);
        $expectedSorted = $expectedKeys;
        sort($expectedSorted);

        if ($keys !== $expectedSorted) {
            throw new InvalidWitnessException(
                "Field {$field}.value must contain exactly format, version, enumClass and case for an Enum assignment.",
            );
        }

        if ($value['format'] !== self::ENUM_FORMAT) {
            throw new InvalidWitnessException(
                "Unsupported enum assignment format in {$field}.value.format: ".(is_scalar($value['format']) ? (string) $value['format'] : get_debug_type($value['format'])),
            );
        }

        if (! is_int($value['version']) || $value['version'] !== self::ENUM_VERSION) {
            throw new InvalidWitnessException("Unsupported enum assignment version in {$field}.value.version.");
        }

        if (! is_string($value['enumClass']) || trim($value['enumClass']) === '') {
            throw new InvalidWitnessException("Field {$field}.value.enumClass must be a non-empty string.");
        }

        if (! is_string($value['case']) || trim($value['case']) === '') {
            throw new InvalidWitnessException("Field {$field}.value.case must be a non-empty string.");
        }

        $class = $value['enumClass'];

        if (! enum_exists($class)) {
            throw new InvalidWitnessException("Unknown enum class in {$field}.value.enumClass: {$class}");
        }

        foreach ($class::cases() as $case) {
            if ($case->name === $value['case']) {
                return new self($name, ExpressionType::Enum, $case);
            }
        }

        throw new InvalidWitnessException("Unknown case {$class}::{$value['case']} in {$field}.value.case.");
    }
}
