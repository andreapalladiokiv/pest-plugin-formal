<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

/**
 * @api
 */
final readonly class RefundPath
{
    /**
     * @param  list<RefundPathStep>  $steps
     */
    public function __construct(
        public RefundState $initialState,
        public array $steps,
        public RefundState $finalState,
    ) {}

    /**
     * @return list<StepKind>
     */
    public function kinds(): array
    {
        return array_map(static fn (RefundPathStep $step): StepKind => $step->kind, $this->steps);
    }
}
