<?php

declare(strict_types=1);

namespace Pest\Formal\Verification;

use Pest\Formal\Lean\DeclarationInspection;
use Pest\Formal\Lean\DeclarationKind;
use Pest\Formal\Lean\Diagnostic;

/**
 * @api
 */
final readonly class VerificationResult
{
    /** @var list<Diagnostic> */
    public readonly array $diagnostics;

    /** @var list<string> */
    public readonly array $disallowedAxioms;

    /**
     * @param  array<array-key, Diagnostic>  $diagnostics
     * @param  array<array-key, string>  $disallowedAxioms
     */
    public function __construct(
        public VerificationStatus $status,
        public string $module,
        public string $declaration,
        public ?string $expectedProposition = null,
        public ?DeclarationInspection $inspection = null,
        array $diagnostics = [],
        array $disallowedAxioms = [],
        public ?string $message = null,
        public ?string $cacheKey = null,
        public bool $cacheHit = false,
    ) {
        $this->diagnostics = array_values($diagnostics);
        $this->disallowedAxioms = array_values($disallowedAxioms);
    }

    public function isVerified(): bool
    {
        if ($this->status !== VerificationStatus::Verified || $this->inspection === null) {
            return false;
        }

        if ($this->inspection->kind !== DeclarationKind::Theorem
            || $this->inspection->name !== $this->declaration
            || $this->inspection->proposition === ''
            || $this->inspection->expectedError !== null
            || $this->disallowedAxioms !== []) {
            return false;
        }

        if (in_array('sorryAx', $this->inspection->axioms, true)) {
            return false;
        }

        return $this->expectedProposition === null
            ? $this->inspection->statementMatches !== false
            : $this->inspection->statementMatches === true;
    }

    public function isCacheHit(): bool
    {
        return $this->cacheHit;
    }

    public function withCacheMetadata(?string $cacheKey, bool $cacheHit): self
    {
        return new self(
            status: $this->status,
            module: $this->module,
            declaration: $this->declaration,
            expectedProposition: $this->expectedProposition,
            inspection: $this->inspection,
            diagnostics: $this->diagnostics,
            disallowedAxioms: $this->disallowedAxioms,
            message: $this->message,
            cacheKey: $cacheKey,
            cacheHit: $cacheHit,
        );
    }

    public function describe(): string
    {
        $lines = [
            "Theorem: {$this->declaration}",
            "Module: {$this->module}",
            "Status: {$this->status->value}",
        ];

        if ($this->message !== null) {
            $lines[] = "Message: {$this->message}";
        }

        if ($this->expectedProposition !== null) {
            $lines[] = "Expected proposition: {$this->expectedProposition}";
        }

        if ($this->inspection !== null) {
            $lines[] = "Kind: {$this->inspection->kind->value}";
            $lines[] = "Proposition: {$this->inspection->proposition}";
            $lines[] = 'Axioms: ' . ($this->inspection->axioms === [] ? '(none)' : implode(', ', $this->inspection->axioms));
        }

        if ($this->disallowedAxioms !== []) {
            $lines[] = 'Disallowed axioms: ' . implode(', ', $this->disallowedAxioms);
        }

        if ($this->diagnostics !== []) {
            $lines[] = 'Diagnostics:';

            foreach ($this->diagnostics as $diagnostic) {
                $lines[] = "  - {$diagnostic->format()}";
            }
        }

        return implode("\n", $lines);
    }
}
