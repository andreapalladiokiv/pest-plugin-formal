<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain\Issue65;

use Money\Money;
use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

final readonly class ConstructorStringAmount
{
    public function __construct(private string $amount) {}

    public function amount(): string
    {
        return $this->amount;
    }
}

final readonly class FactoryStringAmount
{
    private function __construct(private string $amount) {}

    public static function of(string $amount): self
    {
        return new self($amount);
    }

    public function amount(): string
    {
        return $this->amount;
    }
}

final readonly class NonCanonicalStringAmount
{
    public function __construct(private string $amount) {}

    public function amount(): string
    {
        return $this->amount;
    }
}

final readonly class MappedOptionalAmount
{
    public function __construct(
        private int $units,
        private ?int $usage = null,
        private string $note = '',
    ) {}

    public function units(): int
    {
        return $this->units;
    }

    #[Ensures('$this->read() === $this->units')]
    public function read(): int
    {
        return $this->units;
    }
}

final readonly class MappedRequiredAmount
{
    public function __construct(
        private int $units,
        private string $note,
    ) {}

    public function units(): int
    {
        return $this->units;
    }

    #[Ensures('$this->read() === $this->units')]
    public function read(): int
    {
        return $this->units;
    }
}

final readonly class ExplicitOptionalConstructorAmount
{
    public function __construct(
        private int $units,
        private ?int $usage = null,
        private string $note = '',
    ) {}

    public function units(): int
    {
        return $this->units;
    }

    #[Ensures('$this->read() === $this->units')]
    public function read(): int
    {
        return $this->units;
    }
}

final readonly class ExplicitRequiredConstructorAmount
{
    public function __construct(
        private int $units,
        private string $note,
    ) {}

    public function units(): int
    {
        return $this->units;
    }

    #[Ensures('$this->read() === $this->units')]
    public function read(): int
    {
        return $this->units;
    }
}

final class MoneyScaler
{
    #[Requires('$left->amount >= 0 && $left->amount <= 100 && 0 <= $right->amount && $right->amount <= 100')]
    #[Ensures('$this->add($left, $right)->amount === $left->amount + $right->amount')]
    public function add(Money $left, Money $right): Money
    {
        return new Money((int) $left->getAmount() + (int) $right->getAmount(), $left->getCurrency());
    }
}

final class WrongMoneyScaler
{
    #[Requires('$left->amount >= 0 && $left->amount <= 100 && 0 <= $right->amount && $right->amount <= 100')]
    #[Ensures('$this->add($left, $right)->amount === $left->amount + $right->amount')]
    public function add(Money $left, Money $right): Money
    {
        return new Money((int) $left->getAmount() + (int) $right->getAmount() + 1, $left->getCurrency());
    }
}
