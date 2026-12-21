<?php

declare(strict_types=1);

namespace Example\Ledger;

/**
 * One side of a double-entry transaction. The explicit value-object mapping
 * covers the account enum and the nested Money value object.
 */
final readonly class Entry
{
    public function __construct(
        public Account $account,
        public Money $amount,
    ) {}
}
