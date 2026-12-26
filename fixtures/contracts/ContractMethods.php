<?php

declare(strict_types=1);

namespace PestFormalFixture\Contracts;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

final class SubtractionAttributes
{
    #[Requires('0 <= $b')]
    #[Ensures('$result === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class ConflictingSubtraction
{
    #[Requires('0 <= $b')]
    #[Ensures('$result === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class NoAttributes
{
    public function identity(int $x): int
    {
        return $x;
    }
}

final class BooleanContract
{
    #[Requires('$flag')]
    #[Ensures('$result && $flag')]
    public function copyFlag(bool $flag): bool
    {
        return $flag;
    }
}

final class UnsupportedType
{
    public function name(string $value): int
    {
        return 1;
    }
}

final class ReservedResult
{
    public function sub(int $result): int
    {
        return $result;
    }
}

final class UnknownAttributeReference
{
    #[Ensures('$result === $missing')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}


final class LowercaseAttributeContract
{
    #[\pest\formal\contract\requires('0 <= $a')]
    public function positive(int $a): bool
    {
        return $a >= 0;
    }
}

final class DuplicateSubtractionAttributes
{
    #[Requires('0 <= $b')]
    #[Requires('0 <= $b')]
    #[Ensures('$result === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class ProvableSubtractionContract
{
    #[Requires('0 <= $b')]
    #[Ensures('0 <= $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class ThrowingSubtractionContract
{
    #[Requires('0 <= $b')]
    #[Ensures('0 <= $b')]
    public function sub(int $a, int $b): int
    {
        throw new \LogicException('nope');
    }
}

final class Broken
{
    #[Requires('0 <= $b')]
    #[Ensures('0 <= $b')]
    public function sub(int $a, int $b): int
    {
        throw new \LogicException('nope');
    }
}
