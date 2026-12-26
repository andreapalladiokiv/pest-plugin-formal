<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use InvalidArgumentException;
use Pest\Formal\Expression\SourceSpan;

/**
 * Identity-preserving finite enum value. Unlike a backing scalar, equality is
 * strict case identity: class and case name must both match exactly.
  * @api
 */
final readonly class EnumValue
{
    public string $enumClass;

    public function __construct(
        string $enumClass,
        public string $caseName,
        public ?SourceSpan $span = null,
    ) {
        $enum = FiniteEnum::fromClass($enumClass);
        $this->enumClass = $enum->class;

        if (! $enum->hasCase($caseName)) {
            throw new InvalidArgumentException("Unknown case {$caseName} on enum {$enum->class}.");
        }
    }

    public function equals(self $other): bool
    {
        return $this->enumClass === $other->enumClass && $this->caseName === $other->caseName;
    }

    public function describe(): string
    {
        return $this->enumClass . '::' . $this->caseName;
    }
}
