<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain;

final class MutableMoney
{
    public function __construct(
        public int $minorUnits,
        public Currency $currency,
    ) {}
}

final readonly class StringMoney
{
    public function __construct(
        public string $minorUnits,
        public Currency $currency,
    ) {}
}

final readonly class WrongCurrencyMoney
{
    public function __construct(
        public int $minorUnits,
        public Currency $currency,
    ) {}
}

final readonly class ExtraFieldMoney
{
    public function __construct(
        public int $minorUnits,
        public Currency $currency,
        public string $note,
    ) {}
}

final readonly class NodeA
{
    public function __construct(public NodeB $next) {}
}

final readonly class NodeB
{
    public function __construct(public NodeA $next) {}
}


class MutableBase
{
    public array $tags = [];
}

final class InheritedMoney extends MutableBase
{
    public function __construct(
        public readonly int $minorUnits,
        public Currency $currency,
    ) {}
}

trait HiddenMutableState
{
    public int $hidden = 0;
}

final class TraitStateMoney
{
    use HiddenMutableState;

    public function __construct(
        public readonly int $minorUnits,
        public readonly Currency $currency,
    ) {}
}
