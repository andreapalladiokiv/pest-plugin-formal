<?php

declare(strict_types=1);

namespace PestFormalFixture\Contracts;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

enum Direction
{
    case North;
    case South;
}

enum Mode: string
{
    case Fast = 'fast';
    case Slow = 'slow';
}

final class SafeIdentity
{
    #[Ensures('$this->identity($x) === $x')]
    public function identity(int $x): int
    {
        return $x;
    }
}

final class BoundedAddition
{
    #[Requires('0 <= $a && $a <= 10 && 0 <= $b && $b <= 10')]
    #[Ensures('$this->add($a, $b) === $a + $b')]
    public function add(int $a, int $b): int
    {
        return $a + $b;
    }
}

final class WrongAddition
{
    #[Requires('0 <= $a && $a <= 10 && 0 <= $b && $b <= 10')]
    #[Ensures('$this->add($a, $b) === $a + $b')]
    public function add(int $a, int $b): int
    {
        return $a + $b + 1;
    }
}

final class BoundaryWrong
{
    #[Requires('0 <= $x && $x <= 10')]
    #[Ensures('$this->bump($x) === $x + 1')]
    public function bump(int $x): int
    {
        return $x === 10 ? $x : $x + 1;
    }
}

final class MissingEnsures
{
    #[Requires('0 <= $x')]
    public function identity(int $x): int
    {
        return $x;
    }
}

final class ImpossibleRequires
{
    #[Requires('$x > 10 && $x < 10')]
    #[Ensures('$this->impossible($x) === $x')]
    public function impossible(int $x): int
    {
        return $x;
    }
}

final class ThrowingMethod
{
    #[Requires('0 <= $x && $x <= 5')]
    #[Ensures('$this->boom($x) === $x')]
    public function boom(int $x): int
    {
        if ($x === 3) {
            throw new \LogicException('boom at 3');
        }

        return $x;
    }
}

final class FeeMonotonic
{
    #[Requires('0 <= $a && $a <= 5')]
    #[Ensures('$this->fee($a) <= $this->fee($a + 1)')]
    public function fee(int $a): int
    {
        return $a * 2;
    }
}

final class NonCommutativeSubtraction
{
    #[Requires('0 <= $a && $a <= 5 && 0 <= $b && $b <= 5')]
    #[Ensures('$this->commute($a, $b) === $this->commute($b, $a)')]
    public function commute(int $a, int $b): int
    {
        return $a - $b;
    }
}

final class NestedNormalize
{
    #[Requires('-10 <= $x && $x <= 10')]
    #[Ensures('$this->normalize($this->normalize($x)) === $this->normalize($x)')]
    public function normalize(int $x): int
    {
        return $x < 0 ? -$x : $x;
    }
}

final class EnumToggle
{
    #[Ensures('$this->toggle($mode) !== $mode')]
    public function toggle(Mode $mode): Mode
    {
        return $mode === Mode::Fast ? Mode::Slow : Mode::Fast;
    }
}

final class WrongEnumPick
{
    #[Requires('true')]
    #[Ensures('$this->pick($mode) === $mode')]
    public function pick(Mode $mode): Mode
    {
        return Mode::Fast;
    }
}

final class EnumDirectionFlip
{
    #[Requires('true')]
    #[Ensures('$this->flip($this->flip($direction)) === $direction')]
    public function flip(Direction $direction): Direction
    {
        return $direction === Direction::North ? Direction::South : Direction::North;
    }
}


final class ShrinkableWrong
{
    #[Requires('0 <= $x && $x <= 100')]
    #[Ensures('$this->shrink($x) === $x')]
    public function shrink(int $x): int
    {
        return $x <= 50 ? $x : 0;
    }
}

final class ReservedCheckResult
{
    #[Requires('0 <= $result')]
    #[Ensures('$this->copy($result) === $result')]
    public function copy(int $result): int
    {
        return $result;
    }
}

final class NoParameterMethod
{
    #[Ensures('$this->constant() === 1')]
    public function constant(): int
    {
        return 1;
    }
}

final class StaticFeeMonotonic
{
    #[Requires('0 <= $a && $a <= 5')]
    #[Ensures('self::fee($a) <= self::fee($a + 1)')]
    public static function fee(int $a): int
    {
        return $a * 2;
    }
}
