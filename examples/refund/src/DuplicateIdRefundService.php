<?php

declare(strict_types=1);

namespace Example\Refund;

use Pest\Formal\Refund\RefundState;

/**
 * Deliberate duplicate-ID mutation: an already processed ID is accepted again.
 */
final class DuplicateIdRefundService extends RefundService
{
    protected function hasProcessedId(RefundState $state, int $id): bool
    {
        return false;
    }
}
