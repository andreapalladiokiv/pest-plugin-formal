<?php

declare(strict_types=1);

namespace Pest\Formal\Counterexample;

use Pest\Formal\Witness\Witness;
use Pest\Formal\Witness\WitnessDisplay;

/**
 * @api
 */
final readonly class MinimizationResult
{
    /**
     * @param  array<string, int|bool|\UnitEnum>  $originalValues
     * @param  array<string, int|bool|\UnitEnum>  $minimizedValues
     */
    public function __construct(
        public Witness $original,
        public Witness $minimized,
        public array $originalValues,
        public array $minimizedValues,
        public int $attempts,
        public int $maxAttempts,
        public bool $improved,
        public bool $budgetExhausted,
    ) {}

    public function describe(): string
    {
        return sprintf(
            'attempts=%d/%d, improved=%s, budgetExhausted=%s, %s -> %s',
            $this->attempts,
            $this->maxAttempts,
            $this->improved ? 'yes' : 'no',
            $this->budgetExhausted ? 'yes' : 'no',
            json_encode(WitnessDisplay::values($this->originalValues), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            json_encode(WitnessDisplay::values($this->minimizedValues), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );
    }
}
