<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

use Pest\Formal\Verification\VerificationStatus;
use Pest\Formal\Verification\VerificationResult;

/**
 * @api
 */
final readonly class ArithmeticSafetyReport
{
    /**
     * @param  list<ArithmeticObligationResult>  $results
     */
    public function __construct(
        public ArithmeticSafetySpecification $specification,
        public GeneratedArithmeticSafety $generated,
        public array $results,
    ) {}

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
     * @return list<ArithmeticObligationResult>
     */
    public function rangeResults(): array
    {
        return array_values(array_filter(
            $this->results,
            static fn (ArithmeticObligationResult $result): bool => $result->obligation->kind === ArithmeticObligationKind::Range,
        ));
    }

    /**
     * @return list<ArithmeticObligationResult>
     */
    public function divisorResults(): array
    {
        return array_values(array_filter(
            $this->results,
            static fn (ArithmeticObligationResult $result): bool => $result->obligation->kind === ArithmeticObligationKind::ValidDivisor,
        ));
    }

    /**
     * @return list<ArithmeticObligationResult>
     */
    public function failedResults(): array
    {
        return array_values(array_filter(
            $this->results,
            static fn (ArithmeticObligationResult $result): bool => ! $result->isVerified(),
        ));
    }

    public function status(): VerificationStatus
    {
        if ($this->results === []) {
            return VerificationStatus::ProofFailed;
        }

        foreach ($this->results as $result) {
            if (! $result->isVerified()) {
                return $result->verification->status;
            }
        }

        return VerificationStatus::Verified;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'specification' => $this->specification->name,
            'modelOnly' => true,
            'expression' => $this->generated->expression,
            'precondition' => $this->generated->precondition,
            'verified' => $this->isVerified(),
            'status' => $this->status()->value,
            'obligations' => array_map(
                static fn (ArithmeticObligationResult $result): array => [
                    'kind' => $result->obligation->kind->value,
                    'path' => $result->obligation->path,
                    'declaration' => $result->obligation->declaration,
                    'description' => $result->obligation->description,
                    'verified' => $result->isVerified(),
                    'status' => $result->verification->status->value,
                    'message' => $result->verification->message,
                ],
                $this->results,
            ),
        ];
    }

    public function describe(): string
    {
        $lines = [
            'Arithmetic safety: '.$this->specification->name.' (model-only; no PHP source translation claim)',
            'Expression: '.$this->generated->expression,
            'Precondition: '.$this->generated->precondition,
            'Status: '.$this->status()->value,
            'Obligations: '.count($this->results).' (range '.count($this->rangeResults()).', valid divisor '.count($this->divisorResults()).')',
        ];

        foreach ($this->results as $result) {
            $lines[] = sprintf(
                '- %s [%s] %s: %s (%s)',
                $result->obligation->kind->value,
                $result->obligation->path,
                $result->obligation->description,
                $result->verification->status->value,
                $result->obligation->declaration,
            );
        }

        return implode("\n", $lines);
    }
}
