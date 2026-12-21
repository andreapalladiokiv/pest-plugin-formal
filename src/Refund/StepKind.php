<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;

/**
 * @api
 */
enum StepKind: string
{
    case Processed = 'processed';
    case DeclinedDuplicate = 'declinedDuplicate';
    case DeclinedInvalidAmount = 'declinedInvalidAmount';
    case DeclinedExceedsCap = 'declinedExceedsCap';
    case DeclinedByGateway = 'declinedByGateway';
    case MissingOutcome = 'missingOutcome';

    public static function fromString(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidArgumentException("Unknown step kind: {$value}");
    }
}
