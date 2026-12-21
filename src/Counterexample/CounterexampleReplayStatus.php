<?php

declare(strict_types=1);

namespace Pest\Formal\Counterexample;

/**
 * @api
 */
enum CounterexampleReplayStatus: string
{
    case Refuted = 'refuted';
    case PhpDivergence = 'php_divergence';
    case PhpFailure = 'php_failure';
    case ModelFailure = 'model_failure';
    case StaleWitness = 'stale_witness';
    case InvalidWitness = 'invalid_witness';
}
