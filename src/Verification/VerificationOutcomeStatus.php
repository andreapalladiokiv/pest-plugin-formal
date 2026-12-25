<?php

declare(strict_types=1);

namespace Pest\Formal\Verification;

/**
 * The small vocabulary for reporting property verification outcomes.
 *
 * `proven` requires universally checked proof evidence; `refuted` requires a
 * replayable witness. Search exhaustion, timeouts and unavailable backends are
 * `unknown`/`timeout`/`unsupported`, never `proven`. `specification_consistent`
 * reports only that a contract's Requires imply Ensures over the typed model;
 * it is not a proof of a PHP method body or return value and is never treated
 * as a successful method-contract verdict.
  * @api
  */
enum VerificationOutcomeStatus: string
{
    case Proven = 'proven';
    case SpecificationConsistent = 'specification_consistent';
    case Refuted = 'refuted';
    case Unknown = 'unknown';
    case Timeout = 'timeout';
    case Unsupported = 'unsupported';
    case InvalidSpecification = 'invalid_specification';

    public static function fromVerificationStatus(VerificationStatus $status): self
    {
        return match ($status) {
            VerificationStatus::Verified => self::Proven,
            VerificationStatus::Timeout => self::Timeout,
            VerificationStatus::MissingToolchain, VerificationStatus::ProcessFailure => self::Unsupported,
            VerificationStatus::ElaborationFailed, VerificationStatus::ProofFailed, VerificationStatus::SatisfiabilityUnknown => self::Unknown,
            VerificationStatus::DeclarationNotFound,
            VerificationStatus::NotATheorem,
            VerificationStatus::InvalidStatement,
            VerificationStatus::StatementMismatch,
            VerificationStatus::DisallowedAxiom,
            VerificationStatus::ContradictoryAssumptions => self::InvalidSpecification,
        };
    }
}
