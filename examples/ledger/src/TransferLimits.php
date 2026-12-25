<?php

declare(strict_types=1);

namespace Example\Ledger;

use InvalidArgumentException;

/**
 * Integer transfer-limit arithmetic with Pest-declared method contracts.
 */
final class TransferLimits
{
    public function remainingAfter(int $available, int $amount): int
    {
        if ($amount <= 0 || $amount > $available) {
            throw new InvalidArgumentException('Amount must be positive and within the available balance.');
        }

        return $available - $amount;
    }
}
