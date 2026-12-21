<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use Pest\Formal\Expression\SourceSpan;

/**
 * @api
 */
final readonly class ValueObjectField
{
    public function __construct(
        public string $name,
        public string $property,
        public MappedType $type,
        public SourceSpan $span,
        public SourceSpan $mappingSpan,
        public string $declaredPhpType,
    ) {}

    public function describe(): string
    {
        return "{$this->name}: {$this->type->describe()} (property \${$this->property} at {$this->span->format()})";
    }
}
