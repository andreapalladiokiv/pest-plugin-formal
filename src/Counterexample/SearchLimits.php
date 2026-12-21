<?php

declare(strict_types=1);

namespace Pest\Formal\Counterexample;

use InvalidArgumentException;

/**
 * Explicit finite-domain limits for deterministic bounded search.
 *
 * Variables are enumerated in property binding order, integers ascending from
 * integerMin to integerMax and Booleans false then true, until a violation is
 * found or maxAssignments complete assignments have been examined.
  * @api
  */
final readonly class SearchLimits
{
    public function __construct(
        public int $integerMin = -10,
        public int $integerMax = 10,
        public int $maxAssignments = 100_000,
        public ?float $timeoutSeconds = null,
    ) {
        if ($integerMin > $integerMax) {
            throw new InvalidArgumentException('Search integerMin must be less than or equal to integerMax.');
        }

        if ($maxAssignments < 1) {
            throw new InvalidArgumentException('Search maxAssignments must be at least 1.');
        }

        if ($timeoutSeconds !== null && $timeoutSeconds <= 0) {
            throw new InvalidArgumentException('Search timeoutSeconds must be greater than zero when supplied.');
        }
    }

    /**
     * @return array{integerMin: int, integerMax: int, maxAssignments: int, timeoutSeconds: ?float}
     */
    public function toArray(): array
    {
        return [
            'integerMin' => $this->integerMin,
            'integerMax' => $this->integerMax,
            'maxAssignments' => $this->maxAssignments,
            'timeoutSeconds' => $this->timeoutSeconds,
        ];
    }

    public function describe(): string
    {
        return sprintf(
            'integers %d..%d, maxAssignments=%d%s',
            $this->integerMin,
            $this->integerMax,
            $this->maxAssignments,
            $this->timeoutSeconds !== null ? ", timeout={$this->timeoutSeconds}s" : '',
        );
    }
}
