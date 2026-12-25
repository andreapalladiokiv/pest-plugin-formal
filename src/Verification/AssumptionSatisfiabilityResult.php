<?php

declare(strict_types=1);

namespace Pest\Formal\Verification;

/**
 * Result of the shared assumption-satisfiability check. A concrete assignment
 * is present only when it was rechecked by DeclaredSemantics.
 *
 * @internal
 */
final readonly class AssumptionSatisfiabilityResult
{
    /**
     * @param  array<string, mixed>|null  $assignment
     */
    public function __construct(
        public AssumptionSatisfiabilityStatus $status,
        public ?VerificationResult $probe = null,
        public ?array $assignment = null,
        public string $message = '',
    ) {}
}
