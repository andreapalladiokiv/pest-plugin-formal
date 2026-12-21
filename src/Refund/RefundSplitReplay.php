<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

/**
 * @api
 */
final readonly class RefundSplitReplay
{
    public function __construct(
        public int $split,
        public RefundPath $prefix,
        public RefundSnapshot $snapshot,
        public RefundState $restored,
        public RefundPath $suffix,
    ) {}

    public function finalState(): RefundState
    {
        return $this->suffix->finalState;
    }
}
