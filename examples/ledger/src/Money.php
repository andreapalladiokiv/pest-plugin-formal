<?php

declare(strict_types=1);

namespace Example\Ledger;

use InvalidArgumentException;

/**
 * Immutable money value object in integer minor units with an explicit
 * currency. No floating point or implicit currency conversion is allowed.
 */
final readonly class Money
{
    public function __construct(
        public int $minorUnits,
        public Currency $currency,
    ) {}

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minorUnits + $other->minorUnits, $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minorUnits - $other->minorUnits, $this->currency);
    }

    public function isPositive(): bool
    {
        return $this->minorUnits > 0;
    }

    public function equals(self $other): bool
    {
        return $this->minorUnits === $other->minorUnits
            && $this->currency === $other->currency;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException(sprintf(
                'Cannot combine %s and %s amounts without an explicit conversion.',
                $this->currency->value,
                $other->currency->value,
            ));
        }
    }
}
