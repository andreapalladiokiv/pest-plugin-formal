<?php

declare(strict_types=1);

namespace PestFormalFixture\Refund;

/**
 * Injected off-by-one defect: accepts requests that exceed the cap by one unit.
 */
final class OffByOneRefundService extends RefundService
{
    protected function exceedsCap(int $refunded, int $amount, int $captured): bool
    {
        return $refunded + $amount > $captured + 1;
    }
}
