<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

/**
 * @api
 */
final readonly class SplitComparisonResult
{
    public function __construct(
        public int $split,
        public RefundState $livePrefixState,
        public RefundState $restoredState,
        public RefundState $liveFinalState,
        public RefundState $replayFinalState,
        public RefundState $snapshotFinalState,
        public bool $suffixPathMatchesLive,
    ) {}

    public function prefixMatches(): bool
    {
        return $this->livePrefixState->equals($this->restoredState);
    }

    public function fullReplayMatches(): bool
    {
        return $this->liveFinalState->equals($this->replayFinalState);
    }

    public function snapshotReplayMatches(): bool
    {
        return $this->liveFinalState->equals($this->snapshotFinalState);
    }

    public function matches(): bool
    {
        return $this->prefixMatches()
            && $this->fullReplayMatches()
            && $this->snapshotReplayMatches()
            && $this->suffixPathMatchesLive;
    }
}
