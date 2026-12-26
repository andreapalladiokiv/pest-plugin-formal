<?php

declare(strict_types=1);

namespace Example\Refund;

use Pest\Formal\Refund\RefundSnapshot;
use Pest\Formal\Refund\RefundSnapshotStore;
use Pest\Formal\Refund\RefundState;
use Pest\Formal\Refund\SnapshotStore;

/**
 * Deliberate snapshot mutation: restoration increments the running counter.
 * Used to prove the split comparator detects a corrupted snapshot path.
 */
final class MutatedSnapshotStore implements SnapshotStore
{
    public function __construct(private readonly RefundSnapshotStore $inner = new RefundSnapshotStore()) {}

    public function capture(RefundState $state): RefundSnapshot
    {
        return $this->inner->capture($state);
    }

    public function restore(RefundSnapshot $snapshot): RefundState
    {
        $state = $this->inner->restore($snapshot);

        return new RefundState(
            $state->captured,
            $state->refunded + 1,
            $state->processed,
            $state->declined,
        );
    }
}
