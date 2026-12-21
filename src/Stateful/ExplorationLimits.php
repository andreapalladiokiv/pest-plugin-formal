<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class ExplorationLimits
{
    public function __construct(
        public int $maxSteps = 4,
        public int $maxStates = 128,
    ) {
        if ($maxSteps < 0) {
            throw new InvalidArgumentException('Exploration maxSteps must be non-negative.');
        }

        if ($maxStates < 1) {
            throw new InvalidArgumentException('Exploration maxStates must be at least 1.');
        }
    }
}
