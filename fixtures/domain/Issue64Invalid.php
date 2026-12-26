<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain\Issue64Invalid;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

final class MutableBalance
{
    public int $balance = 0;

    #[Ensures('$this->balance === 0')]
    public function reset(): int
    {
        return $this->balance;
    }
}

final class StaticReceiver
{
    #[Requires('$this->amount > 0')]
    public static function bad(int $x): int
    {
        return $x;
    }

    public int $amount = 1;
}

final class BadConstants
{
    public const string NAME = 'constant';

    public const float RATE = 1.5;

    #[Requires('self::NAME')]
    public function label(int $x): int
    {
        return $x;
    }

    #[Requires('self::RATE')]
    public function rate(int $x): int
    {
        return $x;
    }

    #[Requires('self::MISSING === 1')]
    public function missing(int $x): int
    {
        return $x;
    }
}

class LooseLimits
{
    public const int LIMIT = 5;

    #[Requires('$x <= static::LIMIT')]
    public function bounded(int $x): int
    {
        return $x;
    }
}

enum Stage
{
    case Draft;
    case Done;

    #[Requires('$this->field === 1')]
    public function badField(): bool
    {
        return true;
    }
}
