<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

/**
 * @api
 */
final readonly class SourceLocation
{
    public function __construct(
        public string $file,
        public int $line,
        public int $column,
    ) {}

    public function format(): string
    {
        return "{$this->file}:{$this->line}:{$this->column}";
    }
}
