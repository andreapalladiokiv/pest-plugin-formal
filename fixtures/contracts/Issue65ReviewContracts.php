<?php

declare(strict_types=1);

namespace PestFormalFixture\Issue65;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

final readonly class Amount
{
    public function __construct(public int $units) {}

    #[Ensures('$this->add($o)->units === $this->units + $o->units')]
    public function add(self $o): self
    {
        return new self($this->units + $o->units);
    }
}

final readonly class InnerUnits
{
    public function __construct(public int $units) {}
}

final readonly class OuterUnits
{
    public function __construct(public InnerUnits $inner) {}
}

final class NestedOverflow
{
    #[Ensures('$this->bump($outer)->inner->units === $outer->inner->units + 1')]
    public function bump(OuterUnits $outer): OuterUnits
    {
        return new OuterUnits(new InnerUnits($outer->inner->units + 1));
    }
}

final readonly class BrokenConstructor
{
    public function __construct(public int $n)
    {
        if ($n > 1) {
            \undefined_issue65_review_function();
        }
    }

    #[Ensures('$this->copy() === $this->n')]
    public function copy(): int
    {
        return $this->n;
    }
}

final readonly class Percent
{
    public function __construct(public int $n)
    {
        $n >= 0 && $n <= 100 || throw new \InvalidArgumentException('percent');
    }

    #[Ensures('$this->rest() === 100 - $this->n')]
    public function rest(): int
    {
        return $this->n > 90 ? 0 : 100 - $this->n;
    }
}

final readonly class CorrectPercent
{
    public function __construct(public int $n)
    {
        $n >= 0 && $n <= 100 || throw new \InvalidArgumentException('percent');
    }

    #[Ensures('$this->rest() === 100 - $this->n')]
    public function rest(): int
    {
        return 100 - $this->n;
    }
}

final readonly class RareAcceptedValue
{
    public function __construct(public int $n)
    {
        $n === 7 || throw new \InvalidArgumentException('only seven');
    }

    #[Ensures('$this->read() === $this->n + 7 - 7')]
    public function read(): int
    {
        return $this->n;
    }
}

final readonly class OptionalConstructorAmount
{
    public function __construct(
        public int $n,
        public ?int $usage = null,
        public string $note = '',
    ) {}

    #[Ensures('$this->read() === $this->n')]
    public function read(): int
    {
        return $this->n;
    }
}

final class DefaultNoConstructor
{
    private int $limit = 10;

    #[Requires('$this->limit === 10')]
    #[Ensures('$this->read() === 10')]
    public function read(): int
    {
        return $this->limit;
    }
}

final class Subtraction
{
    #[Ensures('$this->sub($a, $b) === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}
