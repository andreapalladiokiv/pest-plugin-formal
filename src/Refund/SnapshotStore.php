<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

/**
 * @api
 */
interface SnapshotStore
{
    public function capture(RefundState $state): RefundSnapshot;

    public function restore(RefundSnapshot $snapshot): RefundState;
}
