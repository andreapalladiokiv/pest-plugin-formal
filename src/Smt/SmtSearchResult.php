<?php

declare(strict_types=1);

namespace Pest\Formal\Smt;

use Pest\Formal\Semantics\SemanticReplay;

final readonly class SmtSearchResult
{
    /**
     * @param  array<string, int|bool>  $assignments
     */
    public function __construct(
        public SmtStatus $status,
        public ?string $solverVersion = null,
        public array $assignments = [],
        public ?string $message = null,
        public ?SemanticReplay $modelReplay = null,
        public string $stdout = '',
        public string $stderr = '',
        public ?int $exitCode = null,
        public ?string $assumptionStatus = null,
        public ?string $violationStatus = null,
    ) {}

    public function hasCounterexample(): bool
    {
        return $this->status === SmtStatus::Sat && $this->modelReplay?->isModelViolation() === true;
    }

    public function isProof(): bool
    {
        // Solver output is search evidence only; it never establishes a proof.
        return false;
    }
}
