<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use Pest\Formal\Lean\Diagnostic;
use Pest\Formal\Lean\DiagnosticSeverity;

/**
 * @api
 */
final readonly class ReportDiagnostic
{
    public function __construct(
        public ReportLocation $location,
        public DiagnosticSeverity $severity,
        public string $message,
        public string $raw = '',
    ) {}

    public static function fromLeanDiagnostic(Diagnostic $diagnostic): self
    {
        return new self(
            ReportLocation::fromSourceLocation($diagnostic->location),
            $diagnostic->severity,
            $diagnostic->message,
            $diagnostic->raw,
        );
    }

    public function format(): string
    {
        return "{$this->location->format()}: {$this->severity->value}: {$this->message}";
    }

    /**
     * @return array{severity: string, message: string, location: array<string, mixed>, raw: string}
     */
    public function toArray(): array
    {
        return [
            'severity' => $this->severity->value,
            'message' => $this->message,
            'location' => $this->location->toArray(),
            'raw' => $this->raw,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $location = is_array($data['location'] ?? null) ? ReportLocation::fromArray($data['location']) : null;
        $severity = is_string($data['severity'] ?? null) ? DiagnosticSeverity::tryFrom($data['severity']) : null;
        $message = $data['message'] ?? null;
        $raw = $data['raw'] ?? '';

        if ($location === null || $severity === null || ! is_string($message) || ! is_string($raw)) {
            return null;
        }

        return new self($location, $severity, $message, $raw);
    }
}
