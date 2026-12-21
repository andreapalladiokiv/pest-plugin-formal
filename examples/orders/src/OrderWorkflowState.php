<?php

declare(strict_types=1);

namespace Example\Orders;

use InvalidArgumentException;

/**
 * Immutable order/inventory state: workflow status plus physical inventory
 * buckets. `stock + reserved + delivered` is the conserved unit count.
 */
final readonly class OrderWorkflowState
{
    public function __construct(
        public OrderStatus $status,
        public int $stock,
        public int $reserved,
        public int $delivered,
    ) {
        if ($stock < 0 || $reserved < 0 || $delivered < 0) {
            throw new InvalidArgumentException('Inventory buckets must be non-negative.');
        }
    }

    public static function initial(int $stock = 5): self
    {
        return new self(OrderStatus::Pending, $stock, 0, 0);
    }

    public function totalUnits(): int
    {
        return $this->stock + $this->reserved + $this->delivered;
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /**
     * @return array{status: string, stock: int, reserved: int, delivered: int}
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'stock' => $this->stock,
            'reserved' => $this->reserved,
            'delivered' => $this->delivered,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'state'): self
    {
        foreach (['status', 'stock', 'reserved', 'delivered'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Missing {$field}.{$key}.");
            }
        }

        if (! is_string($data['status']) || ! is_int($data['stock']) || ! is_int($data['reserved']) || ! is_int($data['delivered'])) {
            throw new InvalidArgumentException("Invalid typed fields in {$field}.");
        }

        return new self(
            OrderStatus::from($data['status']),
            $data['stock'],
            $data['reserved'],
            $data['delivered'],
        );
    }
}
