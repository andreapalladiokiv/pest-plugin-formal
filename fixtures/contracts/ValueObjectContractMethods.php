<?php

declare(strict_types=1);

namespace PestFormalFixture\ValueObjectContracts;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

enum Currency: string
{
    case USD = 'USD';
    case EUR = 'EUR';
}

final readonly class Money
{
    public function __construct(
        public int $minorUnits,
        public Currency $currency,
    ) {}
}

final class MoneyCalculator
{
    #[Requires('$left->currency === $right->currency && -1000 <= $left->minorUnits && $left->minorUnits <= 1000 && -1000 <= $right->minorUnits && $right->minorUnits <= 1000')]
    #[Ensures('$this->subtract($left, $right)->minorUnits === $left->minorUnits - $right->minorUnits')]
    #[Ensures('$this->subtract($left, $right)->currency === $left->currency')]
    public function subtract(Money $left, Money $right): Money
    {
        return new Money($left->minorUnits - $right->minorUnits, $left->currency);
    }
}

final class WrongMoneyCalculator
{
    #[Requires('$left->currency === $right->currency')]
    #[Ensures('$this->subtract($left, $right)->minorUnits === $left->minorUnits - $right->minorUnits')]
    public function subtract(Money $left, Money $right): Money
    {
        return new Money($left->minorUnits - $right->minorUnits + 1, $left->currency);
    }
}

final class ShrinkableMoneyCalculator
{
    #[Requires('0 <= $left->minorUnits && $left->minorUnits <= 100 && 0 <= $right->minorUnits && $right->minorUnits <= 100 && $left->currency === $right->currency')]
    #[Ensures('$this->subtract($left, $right)->minorUnits === $left->minorUnits - $right->minorUnits')]
    public function subtract(Money $left, Money $right): Money
    {
        $difference = $left->minorUnits - $right->minorUnits;

        return new Money($left->minorUnits > 50 ? $difference + 1 : $difference, $left->currency);
    }
}

final class CurrencyRequiredMoneyCalculator
{
    #[Requires('$left->currency === Currency::EUR')]
    #[Ensures('$this->swap($left)->currency === Currency::USD')]
    #[Ensures('$this->swap($left)->minorUnits === $left->minorUnits')]
    public function swap(Money $left): Money
    {
        return new Money($left->minorUnits, Currency::USD);
    }
}

final readonly class PositiveMoney
{
    public function __construct(
        public int $minorUnits,
        public Currency $currency,
    ) {
        if ($minorUnits < 0) {
            throw new \InvalidArgumentException('minorUnits must be non-negative');
        }
    }
}

final class PositiveMoneyAdder
{
    #[Requires('$left->currency === $right->currency && -5 <= $left->minorUnits && $left->minorUnits <= 5 && -5 <= $right->minorUnits && $right->minorUnits <= 5')]
    #[Ensures('$this->add($left, $right)->minorUnits === $left->minorUnits + $right->minorUnits')]
    public function add(PositiveMoney $left, PositiveMoney $right): PositiveMoney
    {
        return new PositiveMoney($left->minorUnits + $right->minorUnits, $left->currency);
    }
}

final readonly class InnerAmount
{
    public function __construct(public int $value) {}
}

final readonly class OuterAmount
{
    public function __construct(public InnerAmount $inner) {}
}

final class NestedAmountCalculator
{
    #[Requires('0 <= $outer->inner->value && $outer->inner->value <= 100')]
    #[Ensures('$this->bump($outer)->inner->value === $outer->inner->value')]
    public function bump(OuterAmount $outer): OuterAmount
    {
        $value = $outer->inner->value;

        return new OuterAmount(new InnerAmount($value > 50 ? $value + 1 : $value));
    }
}

final class HiddenMoney
{
    private function __construct(
        private readonly int $amount,
        private readonly Currency $currency,
    ) {}

    public static function of(int $amount, Currency $currency): self
    {
        return new self($amount, $currency);
    }

    public function amount(): int
    {
        return $this->amount;
    }

    public function currency(): Currency
    {
        return $this->currency;
    }
}

final class HiddenMoneyLedger
{
    #[Requires('0 <= $left->minorUnits && $left->minorUnits <= 20 && 0 <= $right->minorUnits && $right->minorUnits <= 20 && $left->currency === $right->currency')]
    #[Ensures('$this->subtract($left, $right)->minorUnits === $left->minorUnits - $right->minorUnits')]
    #[Ensures('$this->subtract($left, $right)->currency === $left->currency')]
    public function subtract(HiddenMoney $left, HiddenMoney $right): HiddenMoney
    {
        return HiddenMoney::of($left->amount() - $right->amount(), $left->currency());
    }
}

final class PercentageFee
{
    #[Requires('0 <= $x && $x <= 1000')]
    #[Ensures('$this->fee($x) * 100 <= $x * 5')]
    public function fee(int $x): int
    {
        return intdiv($x * 5, 100);
    }
}

final class WrongPercentageFee
{
    #[Requires('0 <= $x && $x <= 1000')]
    #[Ensures('$this->fee($x) * 100 <= $x * 5')]
    public function fee(int $x): int
    {
        return $x * 10;
    }
}

final class NonLiteralMultiplicationContract
{
    #[Requires('0 <= $a && $a <= 10')]
    #[Ensures('$this->product($a, $b) === $a * $b')]
    public function product(int $a, int $b): int
    {
        return $a * $b;
    }
}

final class OtherCallMoneyCalculator
{
    #[Requires('$left->currency === $right->currency')]
    #[Ensures('$this->subtract($left, $right)->minorUnits === $this->subtract($right, $left)->minorUnits')]
    public function subtract(Money $left, Money $right): Money
    {
        return new Money($left->minorUnits - $right->minorUnits, $left->currency);
    }
}

final class MoneyFactory
{
    #[Requires('0 <= $minorUnits && $minorUnits <= 100')]
    #[Ensures('$this->mint($minorUnits)->currency === Currency::USD')]
    #[Ensures('$this->mint($minorUnits)->minorUnits === $minorUnits')]
    public function mint(int $minorUnits): Money
    {
        return new Money($minorUnits, Currency::USD);
    }
}

final class MoneyInspection
{
    #[Ensures('$this->minorUnits($money) === $money->minorUnits')]
    public function minorUnits(Money $money): int
    {
        return $money->minorUnits;
    }
}

final class CurrencyInspection
{
    #[Ensures('$this->currency($money) === $money->currency')]
    public function currency(Money $money): Currency
    {
        return $money->currency;
    }
}
