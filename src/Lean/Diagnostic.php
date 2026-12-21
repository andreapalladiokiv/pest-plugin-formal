<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

/**
 * @api
 */
final readonly class Diagnostic
{
    public function __construct(
        public DiagnosticSeverity $severity,
        public SourceLocation $location,
        public string $message,
        public string $raw,
    ) {}

    public function format(): string
    {
        return sprintf('%s: %s: %s', $this->location->format(), $this->severity->value, $this->message);
    }
}
