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
        public ?string $accessor = null,
        public ?string $propertyClass = null,
    ) {}

    public function describe(): string
    {
        $reader = $this->accessor !== null
            ? "accessor {$this->accessor}()"
            : "property \${$this->property}";

        return "{$this->name}: {$this->type->describe()} ({$reader} at {$this->span->format()})";
    }
}
