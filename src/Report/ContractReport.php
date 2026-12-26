<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use Pest\Formal\Contract\MethodContract;
use RuntimeException;

/**
 * Collects evidence for one method contract and fails with the full contract,
 * method, PHP source location and assumptions when required evidence fails.
 * A successful report needs at least one successful method-contract evidence
 * item; typed-property and other model-only evidence cannot make a report
 * successful on their own.
  * @api
  */
final class ContractReport
{
    /** @var list<ContractEvidence> */
    private array $evidence = [];

    public function __construct(public readonly MethodContract $contract) {}

    public function add(ContractEvidence $evidence): self
    {
        if ($evidence->contract->fingerprint() !== $this->contract->fingerprint()) {
            throw new \InvalidArgumentException('Evidence contract fingerprint does not match report contract.');
        }

        $this->evidence[] = $evidence;

        return $this;
    }

    /**
     * @return list<ContractEvidence>
     */
    public function evidence(): array
    {
        return $this->evidence;
    }

    /**
     * @return list<ContractEvidence>
     */
    public function evidenceOf(ContractEvidenceKind $kind): array
    {
        return array_values(array_filter(
            $this->evidence,
            static fn(ContractEvidence $evidence): bool => $evidence->kind === $kind,
        ));
    }

    public function isEmpty(): bool
    {
        return $this->evidence === [];
    }

    public function isSuccessful(): bool
    {
        if ($this->evidence === []) {
            return false;
        }

        $hasMethodContractEvidence = false;

        foreach ($this->evidence as $evidence) {
            if (! $evidence->isSuccessful()) {
                return false;
            }

            if (self::isMethodContractEvidence($evidence)) {
                $hasMethodContractEvidence = true;
            }
        }

        return $hasMethodContractEvidence;
    }

    public function firstFailure(): ?ContractEvidence
    {
        foreach ($this->evidence as $evidence) {
            if (! $evidence->isSuccessful()) {
                return $evidence;
            }
        }

        return null;
    }

    public function assertPassed(): void
    {
        if ($this->evidence === []) {
            throw new RuntimeException('Contract report has no evidence to assert.');
        }

        $failure = $this->firstFailure();

        if ($failure !== null) {
            throw new ContractCheckFailed($failure);
        }

        if (! $this->isSuccessful()) {
            throw new ContractCheckFailed(null, $this->missingMethodEvidenceMessage());
        }
    }

    private function missingMethodEvidenceMessage(): string
    {
        return implode("\n", [
            "Contract report for {$this->contract->target()} failed: the report has no evidence about the method itself.",
            'Contract: ' . $this->contract->fingerprint(),
            'Source: ' . $this->contract->source->span->format(),
            'Property-only and model-only evidence (such as typed property proofs or arithmetic safety obligations) cannot make a contract report successful on its own.',
            'Provide method-contract evidence, for example a passing sampled PHP check via ContractEvidenceReporter::sampledPhpCheck(), or an approved translated method-contract obligation, and ensure no evidence item has failed.',
        ]);
    }

    private static function isMethodContractEvidence(ContractEvidence $evidence): bool
    {
        if (($evidence->details['claim'] ?? null) === 'typed_property') {
            return false;
        }

        return ($evidence->details['modelOnly'] ?? false) !== true;
    }

    public function describe(): string
    {
        $lines = [
            'Contract report',
            $this->contract->describe(),
        ];

        if ($this->evidence === []) {
            $lines[] = 'Evidence: (none)';
        }

        foreach ($this->evidence as $evidence) {
            $lines[] = '';
            $lines[] = $evidence->describe();
        }

        return implode("\n", $lines);
    }
}
