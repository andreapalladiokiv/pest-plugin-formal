<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

require_once __DIR__ . '/PositiveTraitContract.php';

final class MoneyLedger
{
    #[Requires('$left->currency === $right->currency')]
    #[Ensures('$this->subtractSameCurrency($left, $right)->minorUnits === $left->minorUnits - $right->minorUnits')]
    #[Ensures('$this->subtractSameCurrency($left, $right)->currency === $left->currency')]
    public function subtractSameCurrency(Money $left, Money $right): Money
    {
        if ($left->currency !== $right->currency) {
            throw new \InvalidArgumentException('Currencies must match for ledger subtraction.');
        }

        return new Money($left->minorUnits - $right->minorUnits, $left->currency);
    }
}


final class StaticMoneyLedger
{
    #[Requires('$left->currency === $right->currency')]
    #[Ensures('self::subtract($left, $right)->minorUnits === $left->minorUnits - $right->minorUnits')]
    #[Ensures('self::subtract($left, $right)->currency === $left->currency')]
    public static function subtract(Money $left, Money $right): Money
    {
        return new Money($left->minorUnits - $right->minorUnits, $left->currency);
    }
}

final class LowercaseAttributeMoneyContract
{
    #[\pest\formal\contract\requires('$left->currency === $right->currency')]
    public function sameCurrency(Money $left, Money $right): bool
    {
        return $left->currency === $right->currency;
    }
}

final class TraitContractConsumer
{
    use PositiveTraitContract;
}

final class ResultParameterMoneyLedger
{
    #[Requires('$result->currency === $right->currency')]
    #[Ensures('$this->sub($result, $right)->minorUnits === $result->minorUnits - $right->minorUnits')]
    #[Ensures('$this->sub($result, $right)->currency === $result->currency')]
    public function sub(Money $result, Money $right): Money
    {
        if ($result->currency !== $right->currency) {
            throw new \InvalidArgumentException('Currencies must match for ledger subtraction.');
        }

        return new Money($result->minorUnits - $right->minorUnits, $result->currency);
    }
}


final class ExtraArgumentDomainContract
{
    #[Requires('0 <= $a')]
    #[Ensures('$this->sum($a, $b) === $this->sum($b, $a)')]
    public function sum(int $a, int $b): int
    {
        return $a + $b;
    }
}
