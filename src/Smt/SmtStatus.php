<?php

declare(strict_types=1);

namespace Pest\Formal\Smt;

enum SmtStatus: string
{
    case Sat = 'sat';
    case Unsat = 'unsat';
    case Contradictory = 'contradictory';
    case Unknown = 'unknown';
    case Timeout = 'timeout';
    case Unavailable = 'unavailable';
    case ModelFailure = 'model_failure';
    case InvalidSpecification = 'invalid_specification';

    /**
     * Only a validated SAT model is a counterexample. UNSAT from an untrusted
     * solver is deliberately not a proof.
     */
    public function isCounterexample(): bool
    {
        return $this === self::Sat;
    }
}
