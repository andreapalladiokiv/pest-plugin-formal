<?php

declare(strict_types=1);

namespace Example\Ledger;

/**
 * Deliberate defect fixture: duplicate transfer ids are posted again instead
 * of being declined, breaking idempotency and double-counting the amount.
 */
final class DuplicateAcceptingLedger extends Ledger
{
    protected function isDuplicate(LedgerState $state, int $id): bool
    {
        return false;
    }
}
