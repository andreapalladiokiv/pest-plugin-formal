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
            self::ModelProof => 'model obligation over typed semantics (property proof or contract specification consistency; never PHP method body proof)',
            self::TranslatedObligation => 'translated obligation (PHP source extraction boundary)',
            self::SampledPhpCheck => 'sampled PHP check (concrete executions; not a universal proof)',
        };
    }
}
