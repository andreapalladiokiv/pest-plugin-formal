<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class RefundRequest
{
    public function __construct(
        public int $id,
        public int $amount,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'request'): self
    {
        if (! isset($data['id'], $data['amount'])) {
            throw new InvalidArgumentException("Missing id or amount in {$field}.");
        }

        return new self(
            IntegerCodec::decode($data['id'], "{$field}.id"),
            IntegerCodec::decode($data['amount'], "{$field}.amount"),
        );
    }

    /**
     * @return array{id: string, amount: string}
     */
    public function toArray(): array
    {
        return [
            'id' => IntegerCodec::encode($this->id),
            'amount' => IntegerCodec::encode($this->amount),
        ];
    }
}
