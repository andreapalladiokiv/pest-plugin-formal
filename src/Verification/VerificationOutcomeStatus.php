<?php

declare(strict_types=1);

namespace Pest\Formal\Verification;

/**
 * The small vocabulary for reporting property verification outcomes.
 *
 * `proven` requires universally checked proof evidence; `refuted` requires a
 * replayable witness. Search exhaustion, timeouts and unavailable backends are
 * `unknown`/`timeout`/`unsupported`, never `proven`.
  * @api
  */
enum VerificationOutcomeStatus: string
{
    case Proven = 'proven';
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
            VerificationStatus::ElaborationFailed, VerificationStatus::ProofFailed => self::Unknown,
            VerificationStatus::DeclarationNotFound,
            VerificationStatus::NotATheorem,
            VerificationStatus::InvalidStatement,
            VerificationStatus::StatementMismatch,
            VerificationStatus::DisallowedAxiom,
            VerificationStatus::ContradictoryAssumptions => self::InvalidSpecification,
        };
    }
}
