<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain\Issue64;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

enum Stage: string
{
    case Draft = 'draft';
    case Open = 'open';
    case Closed = 'closed';

    public const int MAX = 3;

    #[Requires('$this === self::Draft && self::MAX === 3')]
    #[Ensures('match ($this) { self::Draft => true, self::Open => false, self::Closed => false }')]
    public function isDraft(): bool
    {
        return $this === self::Draft;
    }
}

final readonly class Limits
{
    public const int MAX = 100;

    public const bool STRICT = true;

    public function __construct(private int $amount) {}

    #[Requires('$this->amount <= self::MAX && self::STRICT && static::MAX === 100')]
    #[Ensures('$this->withTolerance($percent)->amount === $this->amount')]
    public function withTolerance(int $percent): self
    {
        return new self($this->amount + $percent);
    }

    public function amount(): int
    {
        return $this->amount;
    }
}

trait DomainTrait
{
    #[Requires('$this->amount >= self::MIN')]
    #[Ensures('$this->traitValue() === $this->amount')]
    public function traitValue(): int
    {
        return $this->amount;
    }

    #[Requires('$x >= static::MIN')]
    #[Ensures('self::traitIdentity($x) === $x')]
    public static function traitIdentity(int $x): int
    {
        return $x;
    }
}

final readonly class TraitUser
{
    use DomainTrait;

    public const int MIN = 0;

    public function __construct(public int $amount) {}
}

final readonly class Amount
{
    public function __construct(private int $value) {}

    #[Requires('$this->value >= 0 && $other->value >= 0')]
    #[Ensures('$this->add($other)->value === $this->value + $other->value')]
    public function add(self $other): self
    {
        return new self($this->value + $other->value);
    }

    #[Ensures('$this->same($other) === $this->value')]
    public function same(self $other): int
    {
        return $this->value;
    }

    public function value(): int
    {
        return $this->value;
    }
}
