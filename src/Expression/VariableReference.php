<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;

final readonly class VariableReference implements Expression
{
    public function __construct(
        public string $name,
        public ExpressionType $type,
        public ?SourceSpan $span = null,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Variable name must not be empty.');
        }
    }

    public function type(): ExpressionType
    {
        return $this->type;
    }

    public function span(): ?SourceSpan
    {
        return $this->span;
    }
}
