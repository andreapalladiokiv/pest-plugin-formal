<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

final class InvalidDomainCallContracts
{
    #[Ensures('$this->sub($a, $b) === $a - $b')]
    public function subtract(int $a, int $b): int
    {
        return $a - $b;
    }

    #[Ensures('count($a) === $b')]
    public function countCall(int $a, int $b): int
    {
        return $a - $b;
    }

    #[Requires('$this->countCall($a, $b) === $a - $b')]
    public function requiresCall(int $a, int $b): int
    {
        return $a - $b;
    }

    #[Ensures('$this->otherArguments($b, $a) === $b')]
    public function otherArguments(bool $a, int $b): int
    {
        return $b;
    }

    #[Ensures('$this->wrongArity($a) === $a')]
    public function wrongArity(int $a, int $b): int
    {
        return $a + $b;
    }
}
