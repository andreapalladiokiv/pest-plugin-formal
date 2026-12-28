<?php

declare(strict_types=1);

namespace PestFormalFixture\Issue68;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Invariant;
use Pest\Formal\Contract\Requires;

final readonly class DiscountWithoutInvariant
{
    public function __construct(public int $percent)
    {
        $percent >= 0 && $percent <= 100 || throw new \InvalidArgumentException('percent');
    }

    #[Ensures('$this->value() === $this->percent')]
    public function value(): int
    {
        return $this->percent > 90 ? 0 : $this->percent;
    }
}

final class LoggedDiscountWithoutInvariant
{
    /** @var list<int> */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$calls = [];
    }

    public function __construct(public readonly int $percent)
    {
        self::$calls[] = $percent;
        $percent >= 0 && $percent <= 100 || throw new \InvalidArgumentException('percent');
    }

    #[Ensures('$this->value() === $this->percent')]
    public function value(): int
    {
        return $this->percent;
    }
}

final class LoggedSignedRangeWithoutInvariant
{
    /** @var list<int> */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$calls = [];
    }

    public function __construct(public readonly int $value)
    {
        self::$calls[] = $value;
        $value >= -5 && $value <= 5 || throw new \InvalidArgumentException('value');
    }

    #[Ensures('$this->read() === $this->value')]
    public function read(): int
    {
        return $this->value;
    }
}

final class LoggedMultiFieldWithoutInvariant
{
    /** @var list<array{a: int, b: int}> */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$calls = [];
    }

    public function __construct(
        public readonly int $a,
        public readonly int $b,
    ) {
        self::$calls[] = ['a' => $a, 'b' => $b];
        $a >= 0 && $a <= 100 || throw new \InvalidArgumentException('a');
        $b >= -10 && $b <= 10 || throw new \InvalidArgumentException('b');
    }

    #[Ensures('$this->span() === $this->a - $this->b')]
    public function span(): int
    {
        return $this->a - $this->b;
    }
}

final readonly class MultiFieldDiscountWithoutInvariant
{
    public function __construct(
        public int $left,
        public int $right,
    ) {
        $left >= 0 && $left <= 100 || throw new \InvalidArgumentException('left');
        $right >= 0 && $right <= 100 || throw new \InvalidArgumentException('right');
    }

    #[Ensures('$this->value() === $this->left - $this->right')]
    public function value(): int
    {
        return $this->left > 90 ? 0 : $this->left - $this->right;
    }
}

final readonly class ParameterValueWithoutInvariant
{
    public function __construct(public int $percent)
    {
        $percent >= 0 && $percent <= 100 || throw new \InvalidArgumentException('percent');
    }
}

final readonly class ParameterDiscountConsumerWithoutInvariant
{
    #[Ensures('$this->value($value) === $value->percent')]
    public function value(ParameterValueWithoutInvariant $value): int
    {
        return $value->percent > 90 ? 0 : $value->percent;
    }
}

final class AttributeRequiresBoundedWithoutExploration
{
    /** @var list<int> */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$calls = [];
    }

    #[Requires('10 <= $x && $x <= 20')]
    public function __construct(public readonly int $x)
    {
        self::$calls[] = $x;
        $x >= 10 && $x <= 20 || throw new \InvalidArgumentException('x');
    }

    #[Ensures('$this->read() === $this->x')]
    public function read(): int
    {
        return $this->x;
    }
}

final class AttributeRequiresNarrowGuardWithoutExploration
{
    /** @var list<int> */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$calls = [];
    }

    #[Requires('0 <= $x && $x <= 100')]
    public function __construct(public readonly int $x)
    {
        self::$calls[] = $x;
        $x >= 0 && $x <= 50 || throw new \InvalidArgumentException('x');
    }

    #[Ensures('$this->read() === $this->x')]
    public function read(): int
    {
        return $this->x;
    }
}

#[Invariant('0 <= $this->x && $this->x <= 100')]
final class InvariantBoundedWithoutExploration
{
    /** @var list<int> */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$calls = [];
    }

    public function __construct(public readonly int $x)
    {
        self::$calls[] = $x;
        $x >= 0 && $x <= 100 || throw new \InvalidArgumentException('x');
    }

    #[Ensures('$this->read() === $this->x')]
    public function read(): int
    {
        return $this->x;
    }
}
