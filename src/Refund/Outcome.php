<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;

enum Outcome: string
{
    case Processed = 'processed';
    case Declined = 'declined';
    case Missing = 'missing';

    public static function fromString(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidArgumentException("Unknown controlled outcome: {$value}");
    }
}
