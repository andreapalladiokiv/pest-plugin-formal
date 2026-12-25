<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use Pest\Formal\Expression\SourceSpan;

/**
 * One declared PHP enum case with its exact PHP source location.
  * @api
  */
final readonly class EnumCaseDefinition
{
    public function __construct(
        public string $name,
        public SourceSpan $span,
    ) {}

    public function describe(): string
    {
        return "{$this->name} ({$this->span->format()})";
    }
}
