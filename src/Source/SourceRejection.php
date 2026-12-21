<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

use Pest\Formal\Expression\SourceSpan;

final readonly class SourceRejection
{
    public function __construct(
        public string $code,
        public SourceSpan $span,
        public string $reason,
    ) {}

    public function describe(): string
    {
        return "{$this->span->format()}: {$this->reason} [{$this->code}]";
    }
}
