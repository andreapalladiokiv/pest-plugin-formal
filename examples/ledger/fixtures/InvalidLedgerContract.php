<?php

declare(strict_types=1);

namespace Example\Ledger;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

/**
 * Deliberately broken contract fixture for the Pest adapter and optional
 * PHPStan rule. Every method contains one source-located mistake.
 */
final class InvalidLedgerContract
{
    #[Requires('$debit->amount->currency === Currency::JPY')]
    public function staleEnumCase(Entry $debit, Entry $credit): Transaction
    {
        return new Transaction(1, $debit, $credit);
    }

    #[Ensures('$this->misspelledField($debit, $credit)->debit->amount->minorUnit === $debit->amount->minorUnits')]
    public function misspelledField(Entry $debit, Entry $credit): Transaction
    {
        return new Transaction(1, $debit, $credit);
    }

    #[Ensures('$this->incompatibleOperands($debit, $credit)->debit->amount->minorUnits === $debit->amount->currency')]
    public function incompatibleOperands(Entry $debit, Entry $credit): Transaction
    {
        return new Transaction(1, $debit, $credit);
    }
}
