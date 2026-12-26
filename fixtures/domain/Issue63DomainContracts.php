<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain\Issue63;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;
use PestFormalFixture\Domain\Money;

final class PercentageMoneyContract
{
    #[Requires('$left->currency === $right->currency')]
    #[Ensures('$this->subtract($left, $right)->minorUnits * 100 <= $left->minorUnits * 5')]
    public function subtract(Money $left, Money $right): Money
    {
        return new Money($left->minorUnits - $right->minorUnits, $left->currency);
    }
}

final class NonConstantMultiplicationContract
{
    #[Requires('0 <= $a')]
    #[Ensures('$this->product($a, $a) === $a * $a')]
    public function product(int $a, int $b): int
    {
        return $a * $b;
    }
}
