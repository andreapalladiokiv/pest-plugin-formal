<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

/**
 * Versioned evidence kinds used in JSON verification and contract reports.
 *
 * @api
 */
enum ReportEvidenceKind: string
{
    case LeanProof = 'lean_proof';
    case ModelProof = 'model_proof';
    case TranslatedObligation = 'translated_obligation';
    case SampledPhpCheck = 'sampled_php_check';
    case Counterexample = 'counterexample';
    case Conformance = 'conformance';
    case DomainContract = 'domain_contract';

    public static function fromContractEvidenceKind(ContractEvidenceKind $kind): self
    {
        return match ($kind) {
            ContractEvidenceKind::ModelProof => self::ModelProof,
            ContractEvidenceKind::TranslatedObligation => self::TranslatedObligation,
            ContractEvidenceKind::SampledPhpCheck => self::SampledPhpCheck,
        };
    }

    public function describe(): string
    {
        return match ($this) {
            self::LeanProof => 'named Lean theorem or generated proof obligation',
            self::ModelProof => 'typed model obligation over declared assumptions (property proof or contract specification consistency; not PHP method body evidence)',
            self::TranslatedObligation => 'experimental translated source obligation (never proof evidence while ADR 0001 is no-go)',
            self::SampledPhpCheck => 'concrete sampled PHP execution (not a universal proof)',
            self::Counterexample => 'replayed counterexample witness',
            self::Conformance => 'scenario conformance against the executable model',
            self::DomainContract => 'domain contract validation diagnostics',
        };
    }
}
