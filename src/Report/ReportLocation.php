<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use Pest\Formal\Expression\SourceSpan;
use Pest\Formal\Lean\SourceLocation;

/**
 * @api
 */
final readonly class ReportLocation
{
    public function __construct(
        public string $file,
        public int $line,
        public int $column,
        public ?int $endLine = null,
        public ?int $endColumn = null,
    ) {}

    public static function fromSourceLocation(SourceLocation $location): self
    {
        return new self($location->file, $location->line, $location->column);
    }

    public static function fromSpan(SourceSpan $span): self
    {
        return new self($span->file, $span->startLine, $span->startColumn, $span->endLine, $span->endColumn);
    }

    public function format(): string
    {
        return "{$this->file}:{$this->line}:{$this->column}";
    }

    /**
     * @return array{file: string, line: int, column: int, endLine: int|null, endColumn: int|null, formatted: string}
     */
    public function toArray(): array
    {
        return [
            'file' => $this->file,
            'line' => $this->line,
            'column' => $this->column,
            'endLine' => $this->endLine,
            'endColumn' => $this->endColumn,
            'formatted' => $this->format(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        if (! is_string($data['file'] ?? null)
            || ! is_int($data['line'] ?? null)
            || ! is_int($data['column'] ?? null)) {
            return null;
        }

        $endLine = $data['endLine'] ?? null;
        $endColumn = $data['endColumn'] ?? null;

        if (($endLine !== null && ! is_int($endLine)) || ($endColumn !== null && ! is_int($endColumn))) {
            return null;
        }

        return new self($data['file'], $data['line'], $data['column'], $endLine, $endColumn);
    }
}
