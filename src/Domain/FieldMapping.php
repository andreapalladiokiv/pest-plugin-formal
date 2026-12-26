<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use Pest\Formal\Expression\SourceSpan;

/**
 * @api
 */
final readonly class FieldMapping
{
    public function __construct(
        public string $name,
        public string $property,
        public MappedType $type,
        public SourceSpan $span,
        public ?string $accessor = null,
    ) {}
}
