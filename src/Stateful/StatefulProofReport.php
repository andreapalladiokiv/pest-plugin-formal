<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

use Pest\Formal\Verification\VerificationResult;

/**
 * @api
 */
final readonly class StatefulProofReport
{
    public readonly AssuranceBasis $basis;

    /**
     * @param  array<string, VerificationResult>  $results
     */
    public function __construct(
        public GeneratedStatefulObligations $generated,
        public array $results,
    ) {
        $this->basis = AssuranceBasis::InductiveObligations;
    }

    public function isVerified(): bool
    {
        if ($this->results === []) {
            return false;
        }

        foreach ($this->results as $result) {
            if (! $result->isVerified()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<VerificationResult>
     */
    public function resultsFor(string $invariant, StatefulObligationKind $kind): array
    {
        $matches = [];

        foreach ($this->generated->obligations as $obligation) {
            if ($obligation->invariant === $invariant && $obligation->kind === $kind) {
                $result = $this->results[$obligation->declaration] ?? null;

                if ($result !== null) {
                    $matches[] = $result;
                }
            }
        }

        return $matches;
    }

    public function resultFor(string $invariant, StatefulObligationKind $kind): ?VerificationResult
    {
        $results = $this->resultsFor($invariant, $kind);

        foreach ($results as $result) {
            if (! $result->isVerified()) {
                return $result;
            }
        }

        return $results[0] ?? null;
    }

    public function summary(): string
    {
        $passed = count(array_filter(
            $this->results,
            static fn(VerificationResult $result): bool => $result->isVerified(),
        ));

        return sprintf(
            'Inductive proof obligations (base + preservation; not bounded exploration): %d/%d verified',
            $passed,
            count($this->results),
        );
    }

    public function describe(): string
    {
        $lines = [
            'Basis: ' . $this->basis->value,
            $this->summary(),
        ];

        foreach ($this->results as $declaration => $result) {
            $lines[] = "  - {$declaration}: {$result->status->value}";

            if (! $result->isVerified() && $result->message !== '') {
                $lines[] = '    ' . $result->message;
            }
        }

        return implode("\n", $lines);
    }
}
