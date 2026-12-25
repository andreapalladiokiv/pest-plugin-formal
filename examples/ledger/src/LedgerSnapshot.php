<?php

declare(strict_types=1);

namespace Example\Ledger;

final readonly class LedgerSnapshot
{
    private function __construct(public LedgerState $state) {}

    public static function capture(LedgerState $state): self
    {
        return new self(LedgerState::fromArray($state->toArray()));
    }

    public function restore(): LedgerState
    {
        return LedgerState::fromArray($this->state->toArray());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->state->toArray();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(LedgerState::fromArray($data));
    }

    public function equals(self $other): bool
    {
        return $this->state->equals($other->state);
    }
}
