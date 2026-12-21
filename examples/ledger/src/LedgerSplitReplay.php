<?php

declare(strict_types=1);

namespace Example\Ledger;

final readonly class LedgerSplitReplay
{
    public function __construct(
        public int $split,
        public LedgerPath $prefix,
        public LedgerSnapshot $snapshot,
        public LedgerState $restored,
        public LedgerPath $suffix,
    ) {}

    public function finalState(): LedgerState
    {
        return $this->suffix->finalState();
    }
}
