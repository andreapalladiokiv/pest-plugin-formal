<?php

declare(strict_types=1);

namespace Pest\Formal\Verification;

/**
 * @api
 */
enum VerificationStatus: string
{
    case Verified = 'verified';
    case MissingToolchain = 'missing_toolchain';
    case Timeout = 'timeout';
    case ElaborationFailed = 'elaboration_failed';
    case DeclarationNotFound = 'declaration_not_found';
    case NotATheorem = 'not_a_theorem';
    case InvalidStatement = 'invalid_statement';
    case StatementMismatch = 'statement_mismatch';
    case ProofFailed = 'proof_failed';
    case ContradictoryAssumptions = 'contradictory_assumptions';
    case DisallowedAxiom = 'disallowed_axiom';
    case ProcessFailure = 'process_failure';
    case SatisfiabilityUnknown = 'satisfiability_unknown';
}
