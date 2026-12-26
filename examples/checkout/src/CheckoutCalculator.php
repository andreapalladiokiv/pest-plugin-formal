<?php

declare(strict_types=1);

namespace Example\Checkout;

use InvalidArgumentException;
use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

/**
 * Integer-cent pricing with integer percentage tax/discount in basis points.
 *
 * The model-only arithmetic safety obligations in the Pest tests cover the
 * intermediate multiplication before intdiv(); note that this method validates
 * inputs but does not itself check native PHP overflow before multiplying.
 */
final class CheckoutCalculator
{
    #[Requires('0 <= $subtotalMinor')]
    #[Requires('0 <= $percentBasisPoints')]
    #[Requires('$percentBasisPoints <= 10000')]
    #[Ensures('0 <= $this->discountMinor($subtotalMinor, $percentBasisPoints)')]
    #[Ensures('$this->discountMinor($subtotalMinor, $percentBasisPoints) <= $subtotalMinor')]
    public function discountMinor(int $subtotalMinor, int $percentBasisPoints): int
    {
        if ($subtotalMinor < 0) {
            throw new InvalidArgumentException('Subtotal must be non-negative.');
        }

        if ($percentBasisPoints < 0 || $percentBasisPoints > 10000) {
            throw new InvalidArgumentException('Discount must be between 0 and 10000 basis points.');
        }

        return intdiv($subtotalMinor * $percentBasisPoints, 10000);
    }

    public function taxMinor(int $taxableMinor, int $taxBasisPoints): int
    {
        if ($taxableMinor < 0) {
            throw new InvalidArgumentException('Taxable amount must be non-negative.');
        }

        if ($taxBasisPoints < 0) {
            throw new InvalidArgumentException('Tax rate must be non-negative.');
        }

        return intdiv($taxableMinor * $taxBasisPoints, 10000);
    }

    public function payableAfterDiscount(int $subtotalMinor, int $discountMinor): int
    {
        if ($discountMinor < 0 || $discountMinor > $subtotalMinor) {
            throw new InvalidArgumentException('Discount must be within the subtotal.');
        }

        return $subtotalMinor - $discountMinor;
    }

    public function quote(
        int $subtotalMinor,
        ?Coupon $coupon,
        int $taxBasisPoints,
        Currency $currency = Currency::USD,
    ): CheckoutQuote {
        if ($subtotalMinor < 0) {
            throw new InvalidArgumentException('Subtotal must be non-negative.');
        }

        $discount = $coupon === null
            ? 0
            : $this->discountMinor($subtotalMinor, $coupon->percentBasisPoints);
        $taxable = $this->payableAfterDiscount($subtotalMinor, $discount);
        $tax = $this->taxMinor($taxable, $taxBasisPoints);

        return new CheckoutQuote(
            subtotalMinor: $subtotalMinor,
            discountMinor: $discount,
            taxMinor: $tax,
            totalMinor: $taxable + $tax,
            currency: $currency,
        );
    }
}
