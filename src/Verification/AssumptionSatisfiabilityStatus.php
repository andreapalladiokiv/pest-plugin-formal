<?php

declare(strict_types=1);

namespace Pest\Formal\Verification;

/**
 * Outcome of the shared assumption-satisfiability check used before accepting
 * a vacuously verified property or arithmetic-safety obligation.
 *
 * @internal
 */
enum AssumptionSatisfiabilityStatus: string
{
    case Contradictory = 'contradictory';
    case Satisfiable = 'satisfiable';
    case Unknown = 'unknown';
    case Failure = 'failure';
}
