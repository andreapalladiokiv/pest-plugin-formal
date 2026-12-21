<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

/**
 * @api
 */
final readonly class OptimizedAccountingResult
{
    /**
     * @param  list<RefundPathStep>  $steps
     */
    public function __construct(
        public RefundState $finalState,
        public int $runningTotal,
        public int $processedTotal,
        public array $steps,
    ) {}

    public function totalMatchesSum(): bool
    {
        return $this->runningTotal === $this->processedTotal;
    }
}
