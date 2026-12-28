<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain\Issue66Valid;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Invariant;
use Pest\Formal\Contract\Requires;

#[Invariant('0 <= $this->value && $this->value <= self::MAX')]
#[Invariant('$this->value >= 0')]
final readonly class Range
{
    public const int MAX = 10;

    public function __construct(public int $value) {}

    #[Requires('$this->value >= 0')]
    #[Ensures('$this->read() === $this->value')]
    public function read(): int
    {
        return $this->value;
    }
}

#[Invariant('$this->value >= 0')]
trait ValidTraitInvariant {}

#[Invariant('$this->value <= 100')]
class BaseValidInvariant
{
    public function __construct(public int $value) {}
}

#[Invariant('$this->value >= 0')]
final class ChildValidInvariant extends BaseValidInvariant
{
    use ValidTraitInvariant;
}

#[Invariant('0 <= $this->value && $this->value <= 10')]
final class ConstructorWithContractInValid
{
    #[Requires('0 <= $value && $value <= 10')]
    #[Ensures('$this->value === $value')]
    public function __construct(private int $value)
    {
        $value >= 0 || throw new \InvalidArgumentException('value');
    }
}
