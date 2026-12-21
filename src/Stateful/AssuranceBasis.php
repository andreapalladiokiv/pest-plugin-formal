<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

/**
 * @api
 */
enum AssuranceBasis: string
{
    case InductiveObligations = 'inductive_obligations';
    case BoundedExploration = 'bounded_exploration';
}
