<?php

declare(strict_types=1);

namespace Example\Ledger;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

/**
 * Domain contracts for building a validated ledger transaction. The optional
 * PHPStan rule and Pest `domainContract()` adapter share one resolver for
 * these attribute expressions and the mapped Money/Entry/Transaction fields.
 */
final class TransferPolicy
{
    #[Requires('$id > 0')]
    #[Requires('$debit->account !== $credit->account')]
    #[Requires('$debit->amount->currency === $credit->amount->currency')]
    #[Requires('$debit->amount->minorUnits > 0')]
    #[Requires('$debit->amount->minorUnits === $credit->amount->minorUnits')]
    #[Ensures('$this->buildTransaction($id, $debit, $credit)->id === $id')]
    #[Ensures('$this->buildTransaction($id, $debit, $credit)->debit->amount->minorUnits === $debit->amount->minorUnits')]
    #[Ensures('$this->buildTransaction($id, $debit, $credit)->credit->account === $credit->account')]
    public function buildTransaction(int $id, Entry $debit, Entry $credit): Transaction
    {
        return new Transaction($id, $debit, $credit);
    }
}
