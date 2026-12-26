<?php

declare(strict_types=1);

namespace Pest\Formal\Witness;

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
     * @return array<string, int|bool|string>
     */
    public static function values(array $values): array
    {
        $display = [];

        foreach ($values as $name => $value) {
            if ($value instanceof \UnitEnum) {
                $display[$name] = $value::class . '::' . $value->name;
            } else {
                $display[$name] = $value;
            }
        }

        return $display;
    }
}
