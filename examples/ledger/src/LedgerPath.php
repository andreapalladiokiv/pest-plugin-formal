<?php

declare(strict_types=1);

namespace Example\Ledger;

final readonly class LedgerPath
{
    /**
     * @param  list<PostingResult>  $results
     */
    public function __construct(
        public LedgerState $initialState,
        public array $results,
    ) {}

    public function finalState(): LedgerState
    {
        if ($this->results === []) {
            return $this->initialState;
        }

        return $this->results[array_key_last($this->results)]->state;
    }

    /**
     * @return list<PostingStatus>
     */
    public function statuses(): array
    {
        return array_map(static fn (PostingResult $result): PostingStatus => $result->status, $this->results);
    }
}
