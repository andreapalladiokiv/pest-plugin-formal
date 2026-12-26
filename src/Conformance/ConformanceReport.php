<?php

declare(strict_types=1);

namespace Pest\Formal\Conformance;

/**
 * @api
 */
final readonly class ConformanceReport
{
    /**
     * @param  list<ConformanceFailure>  $failures
     */
    public function __construct(
        public int $seed,
        public int $scenarioCount,
        public int $stepCount,
        public int $completedScenarios,
        public int $checkedSteps,
        public int $passedSteps,
        public int $failedSteps,
        public array $failures = [],
    ) {}

    public function isSuccessful(): bool
    {
        return $this->scenarioCount > 0
            && $this->stepCount > 0
            && $this->completedScenarios === $this->scenarioCount
            && $this->checkedSteps === $this->stepCount
            && $this->passedSteps === $this->stepCount
            && $this->failures === []
            && $this->failedSteps === 0;
    }

    public function firstFailure(): ?ConformanceFailure
    {
        return $this->failures[0] ?? null;
    }

    public function summary(): string
    {
        $kind = 'independent PHP conformance; separate from Lean theorem proofs';

        if ($this->isSuccessful()) {
            return "Conformance: {$this->completedScenarios}/{$this->scenarioCount} scenarios, "
                . "{$this->passedSteps}/{$this->stepCount} steps passed, 0 failures ({$kind})";
        }

        return "Conformance: {$this->completedScenarios}/{$this->scenarioCount} scenarios completed, "
            . "{$this->passedSteps}/{$this->stepCount} steps passed, {$this->failedSteps} failed at first divergence ({$kind})";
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
            throw new ConformanceFailed($this);
        }
    }
}
