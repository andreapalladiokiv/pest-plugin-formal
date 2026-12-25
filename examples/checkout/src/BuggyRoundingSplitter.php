<?php

declare(strict_types=1);

namespace Example\Checkout;

/**
 * Deliberate rounding defect: both installments receive floor(total / 2), so
 * an odd-cent total silently loses one cent.
 */
final class BuggyRoundingSplitter
{
    /**
     * @return array{int, int}
     */
    public function split(int $totalMinor): array
    {
        if ($totalMinor < 0) {
            throw new \InvalidArgumentException('Total must be non-negative.');
        }

        $each = intdiv($totalMinor, 2);

        return [$each, $each];
    }
}
