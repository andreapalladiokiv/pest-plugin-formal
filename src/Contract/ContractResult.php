<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\SourceSpan;

/**
 * @api
 */
final readonly class ContractResult
{
    public const string NAME = 'result';

    public function __construct(
        public ExpressionType $type,
        public SourceSpan $span,
    ) {}

    public function describe(): string
    {
        return sprintf('$%s: %s (%s)', self::NAME, $this->type->value, $this->span->format());
    }
}
