<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;

/**
 * @api
 */
enum Outcome: string
{
    case Processed = 'processed';
    case Declined = 'declined';
    case Missing = 'missing';

    public static function fromString(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidArgumentException("Unknown controlled outcome: {$value}");
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
