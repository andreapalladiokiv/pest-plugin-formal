<?php

declare(strict_types=1);

namespace Pest\Formal\Counterexample;

use InvalidArgumentException;
use Pest\Formal\Verification\VerificationOutcome;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Witness\Witness;

/**
 * Result of a counterexample search. Construction rejects a `proven`
 * outcome: search exhaustion, solver UNSAT, timeouts and unavailable solvers
 * can only produce `refuted`, `unknown`, `timeout`, `unsupported` or
 * `invalid_specification`.
  * @api
  */
final readonly class SearchResult
{
    public function __construct(
        public VerificationOutcome $outcome,
        public string $generator,
        public ?SearchLimits $limits = null,
        public int $examined = 0,
        public bool $boundsExhausted = false,
        public bool $budgetExhausted = false,
        public string $stopReason = '',
        public ?string $solverVersion = null,
    ) {
        if ($outcome->status === VerificationOutcomeStatus::Proven) {
            throw new InvalidArgumentException('Counterexample search results can never be reported as proven.');
        }
    }

    public function status(): VerificationOutcomeStatus
    {
        return $this->outcome->status;
    }

    public function isRefuted(): bool
    {
        return $this->outcome->status === VerificationOutcomeStatus::Refuted;
    }

    public function isProven(): bool
    {
        return false;
    }

    public function witness(): ?Witness
    {
        return $this->outcome->witness;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'outcome' => $this->outcome->toArray(),
            'generator' => $this->generator,
            'limits' => $this->limits?->toArray(),
            'examined' => $this->examined,
            'boundsExhausted' => $this->boundsExhausted,
            'budgetExhausted' => $this->budgetExhausted,
            'stopReason' => $this->stopReason,
            'solverVersion' => $this->solverVersion,
        ];
    }
}
