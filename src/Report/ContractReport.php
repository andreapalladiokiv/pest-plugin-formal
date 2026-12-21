<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use Pest\Formal\Contract\MethodContract;
use RuntimeException;

/**
 * Collects evidence for one method contract and fails with the full contract,
 * method, PHP source location and assumptions when required evidence fails.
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
            static fn (ContractEvidence $evidence): bool => $evidence->kind === $kind,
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

        foreach ($this->evidence as $evidence) {
            if (! $evidence->isSuccessful()) {
                return false;
            }
        }

        return true;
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
