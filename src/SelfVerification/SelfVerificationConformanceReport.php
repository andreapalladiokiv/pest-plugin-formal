<?php

declare(strict_types=1);

namespace Pest\Formal\SelfVerification;

/**
 * Sampled PHP translation/semantics/reporting conformance counts, kept
 * separate from universally quantified Lean model proofs.
  * @api
 */
final readonly class SelfVerificationConformanceReport
{
    /**
     * @param  list<SelfVerificationConformanceFailure>  $failures
     */
    public function __construct(
        public int $translationSamples,
        public int $matchedTranslations,
        public int $assignmentSamples,
        public int $matchedAssignments,
        public int $reportingSamples,
        public int $matchedReports,
        public array $failures = [],
    ) {}

    public function isSuccessful(): bool
    {
        return $this->translationSamples > 0
            && $this->assignmentSamples > 0
            && $this->reportingSamples > 0
            && $this->matchedTranslations === $this->translationSamples
            && $this->matchedAssignments === $this->assignmentSamples
            && $this->matchedReports === $this->reportingSamples
            && $this->failures === [];
    }

    public function summary(): string
    {
        $kind = 'sampled PHP conformance; separate from universally quantified Lean model proofs';

        if ($this->isSuccessful()) {
            return "Self-verification conformance: {$this->matchedTranslations}/{$this->translationSamples} translation samples, "
                . "{$this->matchedAssignments}/{$this->assignmentSamples} assignment samples, "
                . "{$this->matchedReports}/{$this->reportingSamples} reporting samples matched ({$kind})";
        }

        $failed = count($this->failures);

        return "Self-verification conformance: {$this->matchedTranslations}/{$this->translationSamples} translation samples, "
            . "{$this->matchedAssignments}/{$this->assignmentSamples} assignment samples, "
            . "{$this->matchedReports}/{$this->reportingSamples} reporting samples matched, {$failed} divergence(s) ({$kind})";
    }

    public function firstFailure(): ?SelfVerificationConformanceFailure
    {
        return $this->failures[0] ?? null;
    }

    public function describe(): string
    {
        $lines = [$this->summary()];

        foreach ($this->failures as $failure) {
            $lines[] = '';
            $lines[] = $failure->describe();
        }

        return implode("\n", $lines);
    }

    public function assertPassed(): void
    {
        if (! $this->isSuccessful()) {
            throw new SelfVerificationConformanceFailed($this);
        }
    }
}
