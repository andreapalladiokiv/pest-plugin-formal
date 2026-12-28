<?php

declare(strict_types=1);

namespace PestFormalFixture\Issue67;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Invariant;
use Pest\Formal\Contract\Requires;

final readonly class Interval
{
    #[Requires('$from <= $to')]
    public function __construct(
        public int $from,
        public int $to,
    ) {}

    #[Requires('0 <= $this->from && $this->to <= 100')]
    #[Ensures('$this->span() === $this->to - $this->from')]
    public function span(): int
    {
        return $this->to - $this->from;
    }
}

#[Invariant('$this->length >= 0')]
final class Length
{
    private int $length;

    #[Requires('$from <= $to')]
    public function __construct(int $from, int $to)
    {
        $this->length = $from <= $to ? 1 : 0;
    }

    public function lengthValue(): int
    {
        return $this->length;
    }
}

final class BoundedConstructor
{
    #[Requires('0 <= $x && $x <= 10')]
    public function __construct(public int $x) {}

    public function x(): int
    {
        return $this->x;
    }
}

final readonly class BoundedReceiver
{
    #[Requires('10 <= $x && $x <= 20')]
    public function __construct(public int $x) {}

    #[Ensures('$this->read() === $this->x')]
    public function read(): int
    {
        return $this->x;
    }
}

#[Invariant('$this->value > 10 && $this->value < 10')]
final readonly class UnsatisfiableGuarded
{
    public function __construct(public int $value)
    {
        if (! ($value > 10 && $value < 10)) {
            throw new \InvalidArgumentException('guarded');
        }
    }
}

final class BrokenConstructorRequires
{
    #[Requires('$from <= $to')]
    public function __construct(public int $from, public int $to)
    {
        if ($from <= $to) {
            throw new \InvalidArgumentException('always refuses valid');
        }
    }
}

final readonly class RequiresConstructorReceiver
{
    #[Requires('$from <= $to')]
    public function __construct(public int $from, public int $to) {}

    #[Requires('0 <= $this->from && $this->to <= 100')]
    #[Ensures('$this->span() === $this->to - $this->from')]
    public function span(): int
    {
        return $this->to - $this->from;
    }
}

#[Invariant('0 <= $this->from && $this->from <= $this->to')]
final readonly class ConstructorRequiresWithInvariant
{
    #[Requires('$from <= $to')]
    public function __construct(public int $from, public int $to)
    {
        $from >= 0 || throw new \InvalidArgumentException('from');
    }

    #[Ensures('$this->read() === $this->from')]
    public function read(): int
    {
        return $this->from;
    }
}

final readonly class FactoryBuilt
{
    #[Requires('$amount >= 0')]
    #[Ensures('$this->amount === $amount')]
    public function __construct(public int $amount) {}

    #[Requires('$this->amount >= 0')]
    #[Ensures('$this->read() === $this->amount')]
    public function read(): int
    {
        return $this->amount;
    }
}

final class ConstructorEnsuresNonReadonly
{
    private int $limit;

    #[Requires('$x >= 0')]
    #[Ensures('$this->limit === $x')]
    public function __construct(int $x)
    {
        $this->limit = $x;
    }

    public function limit(): int
    {
        return $this->limit;
    }
}

final class ConstructorEnsuresWrong
{
    private int $limit;

    #[Requires('0 <= $x && $x <= 10')]
    #[Ensures('$this->limit === $x + 1')]
    public function __construct(int $x)
    {
        $this->limit = $x;
    }

    public function limit(): int
    {
        return $this->limit;
    }
}

final class ConstructorCallsItself
{
    #[Ensures('$this->__construct($percent) === 0')]
    public function __construct(public int $percent) {}
}

final class ConstructorRequiresUsesThis
{
    #[Requires('$this->amount >= 0')]
    public function __construct(public int $amount) {}
}
