<?php

declare(strict_types=1);

namespace Example\Ledger;

final readonly class PostingResult
{
    public function __construct(
        public PostingStatus $status,
        public LedgerState $state,
        public ?Transaction $transaction = null,
    ) {}

    public function accepted(): bool
    {
        return $this->status === PostingStatus::Posted;
    }
}
