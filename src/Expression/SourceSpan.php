<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

/**
 * @api
 */
final readonly class SourceSpan
{
    public function __construct(
        public string $file,
        public int $startLine,
        public int $startColumn,
        public int $endLine,
        public int $endColumn,
    ) {}

    public static function fromOffsets(string $file, string $source, int $startOffset, int $endOffset): self
    {
        $length = strlen($source);
        $start = max(0, min($startOffset, $length));
        $end = max($start, min($endOffset, $length));

        [$startLine, $startColumn] = self::lineColumn($source, $start);
        [$endLine, $endColumn] = self::lineColumn($source, $end);

        return new self($file, $startLine, $startColumn, $endLine, $endColumn);
    }

    public function format(): string
    {
        return "{$this->file}:{$this->startLine}:{$this->startColumn}";
    }

    public function describe(): string
    {
        return "{$this->file}:{$this->startLine}:{$this->startColumn}-{$this->endLine}:{$this->endColumn}";
    }

    /**
     * @return array{int, int}
     */
    private static function lineColumn(string $source, int $offset): array
    {
        $prefix = substr($source, 0, $offset);
        $line = substr_count($prefix, "\n") + 1;
        $lastNewline = strrpos($prefix, "\n");
        $column = $lastNewline === false ? $offset + 1 : $offset - $lastNewline;

        return [$line, max(1, $column)];
    }
}
