<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

use InvalidArgumentException;

/**
 * Result of bounded exploration. It is explicitly not an inductive proof: it
 * only checks the finite command/outcome tree within the configured limits.
  * @api
  */
final readonly class ExplorationReport
{
    public readonly AssuranceBasis $basis;

    /**
     * @param  list<ReachableState>  $states
     * @param  list<InvariantViolation>  $violations
     */
    public function __construct(
        public string $specification,
        public ExplorationLimits $limits,
        public int $exploredTransitions,
        public int $skippedInadmissible,
        public int $maxDepthReached,
        public array $states,
        public array $violations,
        public readonly bool $truncated = false,
    ) {
        $this->basis = AssuranceBasis::BoundedExploration;
    }

    public function isSuccessful(): bool
    {
        return $this->violations === [];
    }

    public function hasViolations(): bool
    {
        return $this->violations !== [];
    }

    public function isProof(): bool
    {
        return false;
    }

    public function summary(): string
    {
        $status = $this->isSuccessful() ? '0 violations' : count($this->violations).' violation(s)';

        return sprintf(
            'Bounded exploration (not a proof): depth<=%d, %d state(s), %d transition(s), %d skipped inadmissible, %s%s',
            $this->limits->maxSteps,
            count($this->states),
            $this->exploredTransitions,
            $this->skippedInadmissible,
            $status,
            $this->truncated ? ', truncated by maxStates' : '',
        );
    }

    public function describe(): string
    {
        $lines = [$this->summary()];

        foreach ($this->violations as $violation) {
            $lines[] = $violation->describe();
        }

        return implode("\n", $lines);
    }
}
