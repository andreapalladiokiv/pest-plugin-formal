<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain\Issue66Invalid;

use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Invariant;
use Pest\Formal\Contract\Requires;

#[Invariant('$this->missing >= 0')]
final class MissingField
{
    public int $value = 1;
}

#[Invariant('$this->name === 1')]
final class BadFieldType
{
    public string $name = 'x';
}

#[Invariant('$this->value() >= 0')]
final class MethodCall
{
    public int $value = 1;

    public function value(): int
    {
        return $this->value;
    }
}

#[Invariant('$x > 0')]
final class Parameter
{
    public int $value = 1;
}

#[Invariant('$this->value')]
final class NonBoolean
{
    public int $value = 1;
}

#[Invariant('self::NAME === self::NAME')]
final class BadConstant
{
    public const string NAME = 'x';
}

#[Invariant('true')]
enum InvalidEnumInvariant
{
    case A;
}

#[Invariant('true')]
interface InvalidInterfaceInvariant {}

final class ConstructorBadCalls
{
    #[Ensures('$this->__construct($x) === 0')]
    public function __construct(public int $x) {}
}

final class ConstructorRequiresThis
{
    #[Requires('$this->x > 0')]
    public function __construct(public int $x) {}
}
