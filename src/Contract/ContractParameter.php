<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\SourceSpan;

/**
 * @api
 */
final readonly class ContractParameter
{
    public function __construct(
        public string $name,
        public ExpressionType $type,
        public SourceSpan $span,
    ) {}

    public function describe(): string
    {
        return sprintf('$%s: %s (%s)', $this->name, $this->type->value, $this->span->format());
    }
}
