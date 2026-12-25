<?php

declare(strict_types=1);

namespace Example\Ledger;

use InvalidArgumentException;

/**
 * Immutable double-entry transaction: a unique transfer id plus equal debit
 * and credit entries in one currency.
 */
final readonly class Transaction
{
    public function __construct(
        public int $id,
        public Entry $debit,
        public Entry $credit,
    ) {
        if ($id <= 0) {
            throw new InvalidArgumentException('Transaction id must be positive.');
        }

        if (! $debit->amount->isPositive()) {
            throw new InvalidArgumentException('Transaction amount must be positive.');
        }

        if (! $debit->amount->equals($credit->amount)) {
            throw new InvalidArgumentException('Debit and credit entries must carry the same amount and currency.');
        }

        if ($debit->account === $credit->account) {
            throw new InvalidArgumentException('Debit and credit accounts must differ.');
        }
    }
}
