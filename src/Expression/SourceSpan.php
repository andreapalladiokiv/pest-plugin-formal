<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

final readonly class SourceSpan
{
    public function __construct(
        public string $file,
        public int $startLine,
        public int $startColumn,
        public int $endLine,
        public int $endColumn,
    ) {}

    public function format(): string
    {
        return "{$this->file}:{$this->startLine}:{$this->startColumn}";
    }

    public function describe(): string
    {
        return "{$this->file}:{$this->startLine}:{$this->startColumn}-{$this->endLine}:{$this->endColumn}";
    }
}
