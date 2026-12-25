<?php

declare(strict_types=1);

namespace Pest\Formal\Replay;

/**
 * @api
 */
enum ReplayClassification: string
{
    case ModelViolation = 'model_violation';
    case ModelFailure = 'model_failure';
    case PhpDivergence = 'php_divergence';
    case PhpFailure = 'php_failure';
}
