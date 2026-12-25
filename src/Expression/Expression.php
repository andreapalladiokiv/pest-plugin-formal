<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

/**
 * @api
 */
interface Expression
{
    public function type(): ExpressionType;

    public function span(): ?SourceSpan;
}
