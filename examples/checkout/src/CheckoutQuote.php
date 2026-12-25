<?php

declare(strict_types=1);

namespace Example\Checkout;

final readonly class CheckoutQuote
{
    public function __construct(
        public int $subtotalMinor,
        public int $discountMinor,
        public int $taxMinor,
        public int $totalMinor,
        public Currency $currency,
    ) {}
}
