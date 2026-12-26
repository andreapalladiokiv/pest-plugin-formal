<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

require_once __DIR__ . '/PositiveTraitContract.php';

final class MoneyLedger
{
    #[Requires('$left->currency === $right->currency')]
    #[Ensures('$result->minorUnits === $left->minorUnits - $right->minorUnits')]
    #[Ensures('$result->currency === $left->currency')]
    public function subtractSameCurrency(Money $left, Money $right): Money
    {
        if ($left->currency !== $right->currency) {
            throw new \InvalidArgumentException('Currencies must match for ledger subtraction.');
        }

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
