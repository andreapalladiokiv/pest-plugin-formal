<?php

declare(strict_types=1);

namespace PestFormalFixture\Contracts;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

final class SubtractionAttributes
{
    #[Requires('0 <= $b')]
    #[Ensures('$this->sub($a, $b) === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class ConflictingSubtraction
{
    #[Requires('0 <= $b')]
    #[Ensures('$this->sub($a, $b) === $a - $b')]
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
    #[Ensures('$this->copyFlag($flag) && $flag')]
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
    #[Requires('0 <= $result')]
    #[Ensures('$this->sub($result) === $result')]
    public function sub(int $result): int
    {
        return $result;
    }
}

final class UnknownAttributeReference
{
    #[Ensures('$this->sub($a, $b) === $missing')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}


final class ResultParameterIndependentContract
{
    #[Requires('0 <= $result')]
    #[Ensures('0 <= $result')]
    public function sub(int $result, int $b): int
    {
        return $result - $b;
    }
}

final class ForeignCallContract
{
    #[Ensures('$this->sub($a, $b) === $a - $b')]
    public function subtract(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class CountCallContract
{
    #[Ensures('count($a) === $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class RequiresCallContract
{
    #[Requires('$this->sub($a, $b) === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class OtherArgumentsContract
{
    #[Ensures('$this->sub($b, $a) === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class MissingArgumentCallContract
{
    #[Ensures('$this->sub($a) === $a')]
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
    #[Ensures('$this->sub($a, $b) === $a - $b')]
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

final class NestedCallContract
{
    #[Ensures('$this->normalize($this->normalize($x)) === $this->normalize($x)')]
    public function normalize(int $x): int
    {
        return $x < 0 ? -$x : $x;
    }
}

final class WrongArgumentTypeContract
{
    #[Ensures('$this->sub($a, $a) === $a')]
    public function sub(int $a, bool $b): int
    {
        return $a;
    }
}

final class BareCallContract
{
    #[Ensures('sub($a, $b) === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class WrongReceiverContract
{
    #[Ensures('$other->sub($a, $b) === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class StaticSubtractionContract
{
    #[Requires('0 <= $b')]
    #[Ensures('self::sub($a, $b) === $a - $b')]
    public static function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class StaticInstanceReceiverContract
{
    #[Ensures('$this->sub($a, $b) === $a - $b')]
    public static function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class InstanceSelfReceiverContract
{
    #[Ensures('self::sub($a, $b) === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class StaticBareCallContract
{
    #[Ensures('sub($a, $b) === $a - $b')]
    public static function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class WrongReceiverForeignCallContract
{
    #[Ensures('$other->sub($a, $b) === $a - $b')]
    public function subtract(int $a, int $b): int
    {
        return $a - $b;
    }
}
