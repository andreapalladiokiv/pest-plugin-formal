<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;

/**
 * Complete immutable snapshot of the refund model state. Snapshot restoration
 * is lossless and independent of the live object graph.
  * @api
  */
final readonly class RefundSnapshot
{
    public function __construct(
        public RefundState $state,
    ) {}

    public static function capture(RefundState $state): self
    {
        return new self(new RefundState(
            captured: $state->captured,
            refunded: $state->refunded,
            processed: array_values($state->processed),
            declined: array_values($state->declined),
        ));
    }

    public function restore(): RefundState
    {
        return new RefundState(
            captured: $this->state->captured,
            refunded: $this->state->refunded,
            processed: array_values($this->state->processed),
            declined: array_values($this->state->declined),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'snapshot'): self
    {
        return new self(RefundState::fromArray($data, $field));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->state->toArray();
    }

    public function equals(self $other): bool
    {
        return $this->state->equals($other->state);
    }
}
