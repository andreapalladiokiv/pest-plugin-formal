<?php

declare(strict_types=1);

namespace Pest\Formal\Witness;

use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\ExpressionType;

/**
 * One typed variable assignment in the portable witness format. Integer values
 * are encoded as canonical decimal JSON strings and decoded without floating
 * point, preserving the full signed 64-bit range losslessly.
  * @api
  */
final readonly class TypedAssignment
{
    public function __construct(
        public string $name,
        public ExpressionType $type,
        public int|bool $value,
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
    }

    /**
     * @return array{name: string, type: string, value: string|bool}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type->value,
            'value' => $this->type === ExpressionType::Integer ? (string) $this->value : $this->value,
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
}
