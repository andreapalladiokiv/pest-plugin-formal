<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;

/**
 * Reference to one finite PHP enum case, mapped to a distinct Lean
 * constructor with strict case identity.
  * @api
  */
final readonly class EnumCaseReference implements Expression
{
    public function __construct(
        public string $enumClass,
        public string $caseName,
        public ?SourceSpan $span = null,
    ) {
        if (trim($enumClass) === '') {
            throw new InvalidArgumentException('Enum class name must not be empty.');
        }

        if (trim($caseName) === '') {
            throw new InvalidArgumentException('Enum case name must not be empty.');
        }
    }

    public function type(): ExpressionType
    {
        return ExpressionType::Enum;
    }

    public function span(): ?SourceSpan
    {
        return $this->span;
    }

    public function label(): string
    {
        return $this->enumClass.'::'.$this->caseName;
    }
}
