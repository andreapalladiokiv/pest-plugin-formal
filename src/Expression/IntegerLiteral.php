<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

/**
 * @api
 */
final readonly class IntegerLiteral implements Expression
{
    public function __construct(
        public int $value,
        public ?SourceSpan $span = null,
    ) {}

    public function type(): ExpressionType
    {
        return ExpressionType::Integer;
    }

    public function span(): ?SourceSpan
    {
        return $this->span;
    }
}
