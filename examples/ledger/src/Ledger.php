<?php

declare(strict_types=1);

namespace Example\Ledger;

/**
 * Native PHP double-entry ledger. Every accepted transfer creates one
 * immutable balanced transaction and updates signed account balances.
 */
class Ledger
{
    public function post(LedgerState $state, int $id, Account $source, Account $destination, Money $amount): PostingResult
    {
        if ($id <= 0) {
            return new PostingResult(PostingStatus::DeclinedInvalidId, $state);
        }

        if ($this->isDuplicate($state, $id)) {
            return new PostingResult(PostingStatus::DeclinedDuplicate, $state);
        }

        if (! $amount->isPositive()) {
            return new PostingResult(PostingStatus::DeclinedInvalidAmount, $state);
        }

        if ($source === $destination) {
            return new PostingResult(PostingStatus::DeclinedSameAccount, $state);
        }

        $transaction = new Transaction(
            id: $id,
            debit: new Entry($destination, $amount),
            credit: new Entry($source, $amount),
        );

        return new PostingResult(PostingStatus::Posted, $state->withTransaction($transaction), $transaction);
    }

    protected function isDuplicate(LedgerState $state, int $id): bool
    {
        return $state->hasTransaction($id);
    }
}
