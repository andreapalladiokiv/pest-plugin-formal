<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Counterexample\MinimizationResult;
use Pest\Formal\Report\ContractCheckFailed;
use Pest\Formal\Report\ContractEvidence;

/**
 * Result of checkContract(): sampled PHP evidence plus seed, input counts and
 * optional minimization metadata. Never a proof.
 *
 * @api
 */
final readonly class ContractCheckResult
{
    public function __construct(
        public MethodContract $contract,
        public ContractEvidence $evidence,
        public int $seed,
        public int $generatedInputs,
        public int $inputCount,
        public ?MinimizationResult $minimization = null,
    ) {}

    public function isSuccessful(): bool
    {
        return $this->evidence->isSuccessful();
    }

    public function describe(): string
    {
        return $this->evidence->describe();
    }

    public function assertPassed(): void
    {
        if (! $this->isSuccessful()) {
            throw new ContractCheckFailed($this->evidence);
        }
    }
}
