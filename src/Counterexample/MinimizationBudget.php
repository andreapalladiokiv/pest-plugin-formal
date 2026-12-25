<?php

declare(strict_types=1);

namespace Pest\Formal\Counterexample;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class MinimizationBudget
{
    public const int DEFAULT_MAX_ATTEMPTS = 200;

    public function __construct(
        public int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
    ) {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('Minimization maxAttempts must be at least 1.');
        }
    }
}
