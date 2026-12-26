<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

/**
 * @api
 */
final readonly class SplitComparisonReport
{
    /**
     * @param  list<int>  $splitPoints
     * @param  list<SplitComparisonResult>  $splits
     */
    public function __construct(
        public int $captured,
        public int $commandCount,
        public array $splitPoints,
        public bool $liveMatchesReplay,
        public ?string $liveReplayDifference,
        public array $splits,
        public RefundPath $livePath,
        public RefundPath $replayPath,
    ) {}

    public function isSuccessful(): bool
    {
        if (! $this->liveMatchesReplay || $this->liveReplayDifference !== null) {
            return false;
        }

        foreach ($this->splits as $split) {
            if (! $split->matches()) {
                return false;
            }
        }

        return true;
    }

    public function firstFailingSplit(): ?SplitComparisonResult
    {
        foreach ($this->splits as $split) {
            if (! $split->matches()) {
                return $split;
            }
        }

        return null;
    }

    public function summary(): string
    {
        if ($this->isSuccessful()) {
            return sprintf(
                'History equivalence: live, replay and snapshot restoration agree at %d generated split point(s) 0..%d',
                count($this->splitPoints),
                $this->commandCount,
            );
        }

        return sprintf(
            'History equivalence failed: %d split point(s) checked for %d command(s)',
            count($this->splitPoints),
            $this->commandCount,
        );
    }

    public function describe(): string
    {
        $lines = [$this->summary()];

        if (! $this->liveMatchesReplay) {
            $lines[] = 'Live vs replay: ' . ($this->liveReplayDifference ?? 'divergence');
        }

        foreach ($this->splits as $split) {
            if ($split->matches()) {
                continue;
            }

            if (! $split->prefixMatches()) {
                $lines[] = sprintf(
                    'Snapshot split %d: restored refunded=%d, processed=%d, declined=%d; live refunded=%d, processed=%d, declined=%d',
                    $split->split,
                    $split->restoredState->refunded,
                    count($split->restoredState->processed),
                    count($split->restoredState->declined),
                    $split->livePrefixState->refunded,
                    count($split->livePrefixState->processed),
                    count($split->livePrefixState->declined),
                );
            }

            if (! $split->fullReplayMatches()) {
                $lines[] = sprintf(
                    'Replay split %d: live refunded=%d, replay refunded=%d',
                    $split->split,
                    $split->liveFinalState->refunded,
                    $split->replayFinalState->refunded,
                );
            }

            if (! $split->snapshotReplayMatches()) {
                $lines[] = sprintf(
                    'Snapshot suffix split %d: live refunded=%d, snapshot replay refunded=%d',
                    $split->split,
                    $split->liveFinalState->refunded,
                    $split->snapshotFinalState->refunded,
                );
            }

            if (! $split->suffixPathMatchesLive) {
                $lines[] = "Snapshot suffix split {$split->split}: step kinds or states diverge from live execution";
            }
        }

        return implode("\n", $lines);
    }
}
