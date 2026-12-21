<?php

declare(strict_types=1);

namespace Example\Orders;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Reserved = 'reserved';
    case Paid = 'paid';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Pending, self::Reserved, self::Paid, self::Shipped => false,
            self::Delivered, self::Cancelled => true,
        };
    }
}
