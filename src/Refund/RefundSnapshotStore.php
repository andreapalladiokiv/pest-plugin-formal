<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

/**
 * @api
 */
final class RefundSnapshotStore implements SnapshotStore
{
    public function capture(RefundState $state): RefundSnapshot
    {
        return RefundSnapshot::capture($state);
    }

    public function restore(RefundSnapshot $snapshot): RefundState
    {
        return $snapshot->restore();
    }
}
