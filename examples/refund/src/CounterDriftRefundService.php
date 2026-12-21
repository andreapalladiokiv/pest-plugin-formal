<?php

declare(strict_types=1);

namespace Example\Refund;

use Pest\Formal\Refund\RefundRequest;
use Pest\Formal\Refund\RefundState;

/**
 * Deliberate counter mutation: the running total drifts by one per processed
 * refund, so the running counter no longer equals the processed sum.
 */
final class CounterDriftRefundService extends RefundService
{
    protected function nextRefunded(RefundState $state, RefundRequest $request): int
    {
        return $state->refunded + $request->amount + 1;
    }
}
