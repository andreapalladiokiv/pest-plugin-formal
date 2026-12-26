<?php

declare(strict_types=1);

namespace PestFormalFixture\Issue66;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Invariant;
use Pest\Formal\Contract\Requires;

#[Invariant('0 <= $this->percent && $this->percent <= 100')]
final readonly class Discount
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

#[Invariant('0 <= $this->percent && $this->percent <= 100')]
final readonly class CorrectDiscount
{
    public function __construct(public int $percent)
    {
        $percent >= 0 && $percent <= 100 || throw new \InvalidArgumentException('percent');
    }

    #[Ensures('$this->value() === $this->percent')]
    public function value(): int
    {
        return $this->percent;
    }
}

#[Invariant('0 <= $this->percent && $this->percent <= 100')]
final readonly class NarrowConstructorDiscount
{
    public function __construct(public int $percent)
    {
        $percent >= 0 && $percent < 100 || throw new \InvalidArgumentException('percent');
    }
}

#[Invariant('0 <= $this->percent && $this->percent <= 100')]
final readonly class WiderConstructorDiscount
{
    public function __construct(public int $percent)
    {
        $percent >= 0 && $percent <= 101 || throw new \InvalidArgumentException('percent');
    }
}

#[Invariant('0 <= $this->percent && $this->percent <= 100')]
final readonly class ErrorConstructorDiscount
{
    public function __construct(public int $percent)
    {
        if ($percent > 100) {
            throw new \Error('broken constructor error');
        }

        $percent >= 0 || throw new \InvalidArgumentException('percent');
    }
}

#[Invariant('$this->value > 10 && $this->value < 10')]
final readonly class UnsatisfiableInvariant
{
    public function __construct(public int $value) {}

    #[Ensures('$this->read() === $this->value')]
    public function read(): int
    {
        return $this->value;
    }
}

#[Invariant('0 <= $this->percent && $this->percent <= 100')]
final class ManualConstructorDiscount
{
    private int $percent;

    public function __construct(int $percent)
    {
        $percent >= 0 && $percent <= 100 || throw new \InvalidArgumentException('percent');

        $this->percent = $percent;
    }

    public function percent(): int
    {
        return $this->percent;
    }
}

#[Invariant('0 <= $this->percent && $this->percent <= 100')]
final class ManualConstructorAcceptsInvalid
{
    private int $percent;

    public function __construct(int $percent)
    {
        $this->percent = $percent;
    }

    public function percent(): int
    {
        return $this->percent;
    }
}

#[Invariant('0 <= $this->value && $this->value <= 10')]
final readonly class ReturnedBox
{
    public function __construct(public int $value) {}

    #[Requires('0 <= $x && $x <= 10')]
    #[Ensures('$this->box($x)->value >= 0')]
    public function box(int $x): self
    {
        return new self($x === 10 ? 11 : $x);
    }
}

#[Invariant('0 <= $this->value && $this->value <= 10')]
final class MutableCounter
{
    public function __construct(public int $value = 0) {}

    #[Ensures('$this->corrupt() === 0')]
    public function corrupt(): int
    {
        $this->value = 11;

        return 0;
    }
}

#[Invariant('$this->base >= 0 && self::BASE_LIMIT === 10')]
readonly class BaseInvariant
{
    public const int BASE_LIMIT = 10;

    public function __construct(private int $base) {}

    public function base(): int
    {
        return $this->base;
    }
}

#[Invariant('$this->child <= 5')]
final readonly class ChildInvariant extends BaseInvariant
{
    public function __construct(private int $child, int $base)
    {
        parent::__construct($base);
    }

    public function child(): int
    {
        return $this->child;
    }

    #[Requires('$this->base <= 100')]
    #[Ensures('$this->sum() === $this->base + $this->child')]
    public function sum(): int
    {
        return $this->base() + $this->child;
    }
}

#[Invariant('$this->amount >= 0')]
trait PositiveTrait {}

#[Invariant('$this->amount <= 100')]
final readonly class TraitInvariantUser
{
    use PositiveTrait;

    public function __construct(public int $amount) {}

    #[Ensures('$this->double() === $this->amount * 2')]
    public function double(): int
    {
        return $this->amount * 2;
    }
}

#[Invariant('$this->value >= 0')]
final readonly class InnerRange
{
    public function __construct(public int $value) {}
}

final readonly class OuterRange
{
    public function __construct(public InnerRange $inner) {}

    #[Requires('0 <= $this->inner->value && $this->inner->value <= 10 && 0 <= $value && $value <= 10')]
    #[Ensures('$this->echoValue($value)->inner->value === $value')]
    public function echoValue(int $value): self
    {
        return new self(new InnerRange($value));
    }
}

#[Invariant('0 <= $this->percent && $this->percent <= 100')]
final readonly class ConstructorEnsuresOwner
{
    #[Requires('0 <= $percent && $percent <= 100')]
    #[Ensures('$this->percent === $percent')]
    public function __construct(private int $percent)
    {
        if ($percent < 0 || $percent > 100) {
            throw new \InvalidArgumentException('percent');
        }
    }

    public function percent(): int
    {
        return $this->percent;
    }
}

final readonly class ConstructorEnsuresWrong
{
    #[Requires('0 <= $percent && $percent <= 100')]
    #[Ensures('$this->percent === $percent + 1')]
    public function __construct(private int $percent)
    {
        if ($percent < 0 || $percent > 100) {
            throw new \InvalidArgumentException('percent');
        }
    }

    public function percent(): int
    {
        return $this->percent;
    }
}

final readonly class ConstructorCallsItself
{
    #[Ensures('$this->__construct($percent) === 0')]
    public function __construct(public int $percent) {}

    #[Requires('$percent > 0')]
    public function bad(int $percent): int
    {
        return $percent;
    }
}

#[Invariant('true')]
enum InvariantOnEnum
{
    case A;
}

#[Invariant('true')]
interface InvariantOnInterface {}

#[Invariant('0 <= $this->value && $this->value <= self::MAX')]
final readonly class ValidInvariant
{
    public const int MAX = 10;

    public function __construct(public int $value) {}

    #[Ensures('$this->read() === $this->value')]
    public function read(): int
    {
        return $this->value;
    }
}

#[Invariant('$this->missing >= 0')]
final class InvalidInvariantField
{
    public int $value = 1;
}

#[Invariant('$this->name === 1')]
final class InvalidInvariantFieldType
{
    public string $name = 'x';
}

#[Invariant('$this->value() >= 0')]
final class InvalidInvariantCall
{
    public int $value = 1;

    public function value(): int
    {
        return $this->value;
    }
}

#[Invariant('$x > 0')]
final class InvalidInvariantParameter
{
    public int $value = 1;
}

#[Invariant('$this->value')]
final class InvalidInvariantNonBoolean
{
    public int $value = 1;
}

#[Invariant('0 <= $this->value <= 10')]
final class InvalidInvariantNumericComparison
{
    public int $value = 1;
}

#[Invariant('self::NAME === self::NAME')]
final class InvalidInvariantConstantType
{
    public const string NAME = 'x';
    public int $value = 1;
}

#[Invariant('0 <= $this->value')]
#[Invariant('$this->value <= 5')]
final readonly class RepeatedInvariant
{
    public function __construct(public int $value) {}

    #[Ensures('$this->read() === $this->value')]
    public function read(): int
    {
        return $this->value;
    }
}

final readonly class RangeEcho
{
    #[Ensures('$this->echoRange($value)->value === $value->value')]
    public function echoRange(InnerRange $value): InnerRange
    {
        return new InnerRange($value->value);
    }
}

final readonly class OuterRangeConsumer
{
    #[Ensures('$this->echoOuter($outer)->inner->value === $outer->inner->value')]
    public function echoOuter(OuterRange $outer): OuterRange
    {
        return new OuterRange(new InnerRange($outer->inner->value));
    }
}

#[Invariant('0 <= $this->percent && $this->percent <= 100')]
final readonly class ExplicitMappedDiscount
{
    private int $percent;

    public function __construct(int $percent)
    {
        $percent >= 0 && $percent <= 100 || throw new \InvalidArgumentException('percent');

        $this->percent = $percent;
    }
}
