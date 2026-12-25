<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;

/**
 * Encodes model integers as decimal JSON strings and decodes them without
 * passing through floating point. This preserves large integers losslessly in
 * JSON fixtures.
  * @api
  */
final class IntegerCodec
{
    public static function encode(int $value): string
    {
        return (string) $value;
    }

    public static function decode(mixed $value, string $field): int
    {
        if (! is_string($value) || preg_match('/^-?(?:0|[1-9][0-9]*)$/', $value) !== 1) {
            throw new InvalidArgumentException("Field {$field} must be a decimal integer string.");
        }

        $decoded = (int) $value;

        if ((string) $decoded !== $value) {
            throw new InvalidArgumentException("Field {$field} is outside the supported PHP integer range: {$value}");
        }

        return $decoded;
    }
}
