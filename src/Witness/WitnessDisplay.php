<?php

declare(strict_types=1);

namespace Pest\Formal\Witness;

use Pest\Formal\Domain\ValueObjectValue;

/**
 * Converts typed witness values into deterministic, JSON-safe display values.
 * Enum cases keep their class and case identity instead of relying on a
 * backing scalar or failing JSON serialization for unbacked enums.
 *
 * @internal
 */
final class WitnessDisplay
{
    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function values(array $values): array
    {
        $display = [];

        foreach ($values as $name => $value) {
            $display[$name] = self::value($value);
        }

        return $display;
    }

    public static function value(mixed $value): mixed
    {
        if ($value instanceof \UnitEnum) {
            return $value::class . '::' . $value->name;
        }

        if ($value instanceof ValueObjectValue) {
            $fields = [];

            foreach ($value->mapping->fields as $field) {
                $fields[$field->name] = self::value($value->fields[$field->name] ?? null);
            }

            return $fields;
        }

        if (is_array($value)) {
            $display = [];

            foreach ($value as $key => $item) {
                $display[$key] = self::value($item);
            }

            return $display;
        }

        return $value;
    }
}
