<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionFormatter;
use Pest\Formal\Expression\VariableBinding;

final readonly class MethodExtraction
{
    /**
     * @param  list<VariableBinding>  $bindings
     */
    public function __construct(
        public MethodSource $source,
        public ExtractionStatus $status,
        public bool $translationApproved,
        public array $bindings = [],
        public ?Expression $expression = null,
        public ?SourceRejection $rejection = null,
        public ?MethodSourceChange $change = null,
    ) {}

    public function isExtracted(): bool
    {
        return $this->status === ExtractionStatus::Extracted && $this->expression !== null;
    }

    public function isRejected(): bool
    {
        return $this->status === ExtractionStatus::Rejected;
    }

    /**
     * Only an approved translation may generate proof obligations.
     */
    public function isProofEligible(): bool
    {
        return $this->isExtracted() && $this->translationApproved;
    }

    /**
     * Extracted expressions from the current no-go decision remain
     * experimental prototype data, never proof evidence.
     */
    public function isExperimental(): bool
    {
        return $this->isExtracted() && ! $this->translationApproved;
    }

    public function describe(): string
    {
        $lines = [
            'Status: ' . $this->status->value,
            'Method: ' . $this->source->target(),
            "Source: {$this->source->file}:{$this->source->span->startLine}:{$this->source->span->startColumn}",
            'Source fingerprint: ' . $this->source->fingerprint,
            'Translation: ' . ($this->translationApproved ? 'approved' : 'experimental (source translation is no_go in ADR 0001; not proof evidence)'),
        ];

        if ($this->expression !== null) {
            $lines[] = 'Expression: ' . ExpressionFormatter::format($this->expression);
        }

        if ($this->expression !== null && $this->expression->span() !== null) {
            $lines[] = 'Expression location: ' . $this->expression->span()->format();
        }

        if ($this->rejection !== null) {
            $lines[] = 'Rejection: ' . $this->rejection->describe();
        }

        if ($this->change !== null) {
            $lines[] = 'Source change: ' . $this->change->describe();
        }

        return implode("\n", $lines);
    }
}
