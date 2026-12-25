<?php

declare(strict_types=1);

namespace Example\Checkout;

use InvalidArgumentException;

/**
 * Correct floor-cent installment splitter: odd totals give the extra cent to
 * the first installment, so the shares never lose or invent a cent.
 */
final class PaymentSplitter
{
    /**
     * @return array{int, int}
     */
    public function split(int $totalMinor): array
    {
        if ($totalMinor < 0) {
            throw new InvalidArgumentException('Total must be non-negative.');
        }

        $second = intdiv($totalMinor, 2);

        return [$totalMinor - $second, $second];
    }
}
