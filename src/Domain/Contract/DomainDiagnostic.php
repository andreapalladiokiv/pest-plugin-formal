<?php

declare(strict_types=1);

namespace Pest\Formal\Domain\Contract;

use Pest\Formal\Expression\SourceSpan;

/**
 * @api
 */
final readonly class DomainDiagnostic
{
    public function __construct(
        public string $code,
        public string $message,
        public SourceSpan $span,
    ) {}

    public function describe(): string
    {
        return "{$this->span->format()}: [{$this->code}] {$this->message}";
    }

    /**
     * @return array{code: string, message: string, file: string, line: int, column: int}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'message' => $this->message,
            'file' => $this->span->file,
            'line' => $this->span->startLine,
            'column' => $this->span->startColumn,
        ];
    }
}
