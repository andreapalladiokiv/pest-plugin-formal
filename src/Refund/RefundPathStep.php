<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

/**
 * @api
 */
final readonly class RefundPathStep
{
    public function __construct(
        public int $index,
        public RefundRequest $request,
        public Outcome $outcome,
        public StepKind $kind,
        public RefundState $state,
    ) {}
}
