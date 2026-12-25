<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain;

use Pest\Formal\Contract\Requires;

final class InvalidDomainOperatorsContract
{
    #[Requires('$left === $right')]
    public function valueObjectIdentity(Money $left, Money $right): bool
    {
        return $left === $right;
    }

    #[Requires('$a || $b')]
    public function disjunction(bool $a, bool $b): bool
    {
        return $a || $b;
    }

    #[Requires('!$a')]
    public function negation(bool $a): bool
    {
        return ! $a;
    }

    #[Requires('$left !== $right')]
    public function valueObjectNotIdentity(Money $left, Money $right): bool
    {
        return $left !== $right;
    }
}
