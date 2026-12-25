<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

/**
 * @api
 */
final readonly class BooleanLiteral implements Expression
{
    public function __construct(
        public bool $value,
        public ?SourceSpan $span = null,
    ) {}

    public function type(): ExpressionType
    {
        return ExpressionType::Boolean;
    }

    public function span(): ?SourceSpan
    {
        return $this->span;
    }
}
