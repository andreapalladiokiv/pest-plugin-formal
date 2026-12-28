<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionCanonicalizer;
use Pest\Formal\Expression\ExpressionFormatter;
use Pest\Formal\Expression\SourceSpan;

/**
 * Discovered class invariant condition with its declaring class/trait and PHP
 * source location. Parent-class and trait invariants are represented the same
 * way as invariants declared directly on the class.
 *
 * @api
 */
final readonly class ClassInvariant
{
    public function __construct(
        public string $declaringClass,
        public Expression $expression,
        public SourceSpan $span,
        public ContractSource $source = ContractSource::Attribute,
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
            'Invariant of %s: %s [%s at %s]',
            $this->declaringClass,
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
            'declaringClass' => $this->declaringClass,
            'expression' => $this->format(),
            'canonical' => $this->canonical(),
            'source' => $this->source->value,
            'location' => $this->span->describe(),
        ];
    }
}
