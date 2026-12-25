<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionCanonicalizer;
use Pest\Formal\Expression\ExpressionFormatter;
use Pest\Formal\Expression\SourceSpan;

/**
 * @api
 */
final readonly class ContractClause
{
    public function __construct(
        public ContractClauseKind $kind,
        public Expression $expression,
        public SourceSpan $span,
        public ContractSource $source,
    ) {}

    public function canonical(): string
    {
        return ExpressionCanonicalizer::canonical($this->expression);
    }

    public function format(): string
    {
        return ExpressionFormatter::format($this->expression);
    }

    public function describe(): string
    {
        return sprintf(
            '%s: %s [%s at %s]',
            ucfirst($this->kind->value),
            $this->format(),
            $this->source->value,
            $this->span->format(),
        );
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'expression' => $this->format(),
            'canonical' => $this->canonical(),
            'source' => $this->source->value,
            'location' => $this->span->describe(),
        ];
    }
}
