<?php

declare(strict_types=1);

namespace Example\Checkout;

use InvalidArgumentException;

/**
 * Percentage coupon stored in basis points (10000 = 100%).
 */
final readonly class Coupon
{
    public function __construct(
        public string $code,
        public int $percentBasisPoints,
    ) {
        if ($this->code === '') {
            throw new InvalidArgumentException('Coupon code must not be empty.');
        }

        if ($this->percentBasisPoints < 0 || $this->percentBasisPoints > 10000) {
            throw new InvalidArgumentException('Coupon percentage must be between 0 and 10000 basis points.');
        }
    }
}
