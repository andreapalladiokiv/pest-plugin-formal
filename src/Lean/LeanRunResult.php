<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

/**
 * @api
 */
final readonly class LeanRunResult
{
    /**
     * @param  list<Diagnostic>  $diagnostics
     */
    public function __construct(
        public LeanRunStatus $status,
        public string $module,
        public string $declaration,
        public array $diagnostics = [],
        public string $stdout = '',
        public string $stderr = '',
        public ?int $exitCode = null,
        public ?DeclarationInspection $inspection = null,
        public ?string $message = null,
    ) {}

    public function isSuccess(): bool
    {
        return $this->status === LeanRunStatus::Success && $this->inspection !== null;
    }

    public function output(): string
    {
        return trim(implode("\n", array_filter([$this->stdout, $this->stderr], static fn (string $part): bool => $part !== '')));
    }
}
