<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

/**
 * @api
 */
enum ContractEvidenceKind: string
{
    case ModelProof = 'model_proof';
    case TranslatedObligation = 'translated_obligation';
    case SampledPhpCheck = 'sampled_php_check';

    public function describe(): string
    {
        return match ($this) {
            self::ModelProof => 'model proof (typed model semantics; universal Lean obligation)',
            self::TranslatedObligation => 'translated obligation (PHP source extraction boundary)',
            self::SampledPhpCheck => 'sampled PHP check (concrete executions; not a universal proof)',
        };
    }
}
