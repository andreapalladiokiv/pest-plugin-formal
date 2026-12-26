<?php

declare(strict_types=1);

namespace PestFormalFixture\Issue64;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

enum Currency: string
{
    case USD = 'USD';
    case EUR = 'EUR';
}

enum OrderState: string
{
    case Draft = 'draft';
    case Confirmed = 'confirmed';
    case Shipped = 'shipped';

    public const int MAX_STEPS = 2;

    public const bool RETRYABLE = false;

    #[Requires('$this === self::Draft && self::MAX_STEPS === 2 && self::RETRYABLE === false')]
    #[Ensures('match ($this) { self::Draft => true, self::Confirmed => false, self::Shipped => false }')]
    public function isDraft(): bool
    {
        return $this === self::Draft;
    }

    #[Requires('$this === self::Draft')]
    #[Ensures('$this->confirm() === self::Confirmed')]
    public function confirm(): self
    {
        return match ($this) {
            self::Draft => self::Confirmed,
            self::Confirmed => self::Confirmed,
            self::Shipped => self::Shipped,
        };
    }

    #[Requires('static::Draft === self::Draft')]
    #[Ensures('match ($this) { self::Draft => $this->alwaysTrue() === true, self::Confirmed => false, self::Shipped => false }')]
    public function alwaysTrue(): bool
    {
        return true;
    }

    #[Ensures('$this->allCases() === true')]
    public function allCases(): bool
    {
        return true;
    }
}

final readonly class Limits
{
    public const int MAX_PERCENT = 100;

    public const bool STRICT = true;

    public const Currency DEFAULT_CURRENCY = Currency::USD;

    public const string LABEL = 'limits';

    public const float RATIO = 1.5;

    public function __construct(
        private int $amount,
        private int $used,
    ) {}

    #[Requires('$this->used <= self::MAX_PERCENT && self::STRICT && self::DEFAULT_CURRENCY === Currency::USD && 0 <= $percent && $percent <= 10')]
    #[Ensures('$this->withTolerance($percent)->amount === $this->amount')]
    public function withTolerance(int $percent): self
    {
        return new self($this->amount, $this->used + $percent);
    }

    #[Requires('$this->amount >= 0')]
    #[Ensures('$this->clamp($percent)->amount <= self::MAX_PERCENT')]
    public function clamp(int $percent): self
    {
        return new self(min(self::MAX_PERCENT, $this->amount + $percent), $this->used);
    }

    #[Requires('$x <= self::MAX_PERCENT')]
    #[Ensures('$this->identity($x) === $x')]
    public function identity(int $x): int
    {
        return $x;
    }

    public function amount(): int
    {
        return $this->amount;
    }

    public function used(): int
    {
        return $this->used;
    }
}

final readonly class Amount
{
    public function __construct(public int $value) {}

    #[Requires('0 <= $this->value && $this->value <= 100 && 0 <= $other->value && $other->value <= 100')]
    #[Ensures('$this->add($other)->value === $this->value + $other->value')]
    public function add(self $other): self
    {
        return new self($this->value + $other->value);
    }

    #[Requires('0 <= $this->value && $this->value <= 100 && 0 <= $delta && $delta <= 10')]
    #[Ensures('$this->scaled($delta)->value === $this->value + $delta')]
    public function scaled(int $delta): static
    {
        return new self($this->value + $delta);
    }
}

final readonly class MappedAmount
{
    public function __construct(public int $value) {}

    #[Requires('0 <= $this->value && $this->value <= 100 && 0 <= $delta && $delta <= 10')]
    #[Ensures('$this->grow($delta)->value === $this->value + $delta')]
    public function grow(int $delta): self
    {
        return new self($this->value + $delta);
    }
}

final class MappedBox
{
    public function __construct(public readonly int $size) {}

    #[Requires('0 <= $this->size && $this->size <= 100 && 0 <= $delta && $delta <= 10')]
    #[Ensures('$this->grow($delta)->size === $this->size + $delta')]
    public function grow(int $delta): self
    {
        $size = $this->size > 50 ? $this->size + $delta + 1 : $this->size + $delta;

        return new self($size);
    }
}

final class PositiveBox
{
    public function __construct(public readonly int $size)
    {
        if ($size < 0) {
            throw new \InvalidArgumentException('size must be non-negative');
        }
    }

    #[Requires('-2 <= $this->size && $this->size <= 2 && 0 <= $delta && $delta <= 2')]
    #[Ensures('$this->shift($delta)->size === $this->size + $delta + 10')]
    public function shift(int $delta): self
    {
        return new self($this->size + $delta + 10);
    }
}

final readonly class HiddenBox
{
    private function __construct(private int $amount) {}

    public static function of(int $amount): self
    {
        return new self($amount);
    }

    public function amount(): int
    {
        return $this->amount;
    }

    #[Requires('0 <= $this->minorUnits && $this->minorUnits <= 100 && 0 <= $delta && $delta <= 10')]
    #[Ensures('$this->grow($delta)->minorUnits === $this->minorUnits + $delta')]
    public function grow(int $delta): self
    {
        return self::of($this->amount + $delta);
    }
}

final class MutableAccount
{
    public int $balance = 0;

    #[Ensures('$this->balance === 0')]
    public function deposit(int $amount): int
    {
        $this->balance += $amount;

        return $this->balance;
    }

    #[Requires('$this->balance >= 0')]
    public function balance(int $amount): int
    {
        return $this->balance;
    }
}

final class StaticUsesThis
{
    #[Requires('$this->value > 0')]
    public static function bad(int $x): int
    {
        return $x;
    }

    public int $value = 1;
}

final class ConstantCases
{
    public const int LIMIT = 10;

    public const bool ENABLED = true;

    public const Currency USD = Currency::USD;

    public const string NAME = 'constant';

    public const float RATE = 1.5;

    #[Requires('0 <= $x && $x <= self::LIMIT && self::ENABLED && self::USD === Currency::USD')]
    #[Ensures('$this->bounded($x) === $x')]
    public function bounded(int $x): int
    {
        return $x;
    }

    #[Requires('self::NAME === self::NAME')]
    #[Ensures('$this->badString($x) === $x')]
    public function badString(int $x): int
    {
        return $x;
    }

    #[Requires('self::RATE >= 0')]
    #[Ensures('$this->badFloat($x) === $x')]
    public function badFloat(int $x): int
    {
        return $x;
    }

    #[Requires('self::MISSING === 1')]
    #[Ensures('$this->unknown($x) === $x')]
    public function unknown(int $x): int
    {
        return $x;
    }
}

class LooseLimits
{
    public const int LIMIT = 5;

    #[Requires('$x <= static::LIMIT')]
    #[Ensures('$this->bounded($x) === $x')]
    public function bounded(int $x): int
    {
        return $x;
    }
}

final class FinalLimits
{
    public const int LIMIT = 5;

    #[Requires('$x <= static::LIMIT')]
    #[Ensures('$this->bounded($x) === $x')]
    public function bounded(int $x): int
    {
        return $x;
    }
}

class FinalConstantLimits
{
    final public const int LIMIT = 5;

    #[Requires('$x <= static::LIMIT')]
    #[Ensures('$this->bounded($x) === $x')]
    public function bounded(int $x): int
    {
        return $x;
    }
}

trait ContractedTrait
{
    #[Requires('$this->hidden >= self::MIN && $this->hidden <= 100 && 0 <= $x && $x <= 10')]
    #[Ensures('$this->traitValue($x) === $this->hidden + $x')]
    public function traitValue(int $x): int
    {
        return $this->hidden + $x;
    }

    #[Requires('$x >= self::MIN')]
    #[Ensures('self::traitIdentity($x) === $x')]
    public static function traitIdentity(int $x): int
    {
        return $x;
    }
}

final readonly class TraitUser
{
    use ContractedTrait;

    public const int MIN = 0;

    public function __construct(private int $hidden) {}

    public function hidden(): int
    {
        return $this->hidden;
    }
}
