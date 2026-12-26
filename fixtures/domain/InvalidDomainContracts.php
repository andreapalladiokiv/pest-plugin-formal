<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

final class BrokenMoneyContract
{
    #[Requires('$left->currency !== Currency::JPY')]
    public function staleEnumCase(Money $left): Money
    {
        return $left;
    }

    #[Ensures('$this->misspelledField($left)->minorUnit === $left->minorUnits')]
    public function misspelledField(Money $left): Money
    {
        return $left;
    }

    #[Ensures('$this->incompatibleOperands($left)->minorUnits === $left->currency')]
    public function incompatibleOperands(Money $left): Money
    {
        return $left;
    }
}


final class LowercaseBrokenContract
{
    #[\pest\formal\contract\requires('0 <= $missing')]
    public function unknownReference(int $a): bool
    {
        return $a >= 0;
    }
}

final class EmptyMatchContract
{
    #[Requires('match ($state) {}')]
    public function emptyMatch(EmptyState $state): bool
    {
        return true;
    }
}
