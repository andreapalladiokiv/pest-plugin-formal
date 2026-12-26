<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;
use Pest\Formal\Conformance\RefundImplementation;

/**
 * Compares live event application, full replay and snapshot restoration plus
 * suffix replay at generated split points (by default every 0..n split).
  * @api
  */
final class RefundHistoryComparator
{
    public function __construct(
        private readonly RefundReplayer $replayer = new RefundReplayer(),
    ) {}

    /**
     * @param  array<mixed>|null  $splitPoints
     */
    public function compare(
        RefundHistory $history,
        RefundImplementation $implementation,
        ?SnapshotStore $snapshots = null,
        ?array $splitPoints = null,
    ): SplitComparisonReport {
        $snapshots ??= new RefundSnapshotStore();
        $steps = $history->steps();
        $count = count($steps);
        $initial = $history->initialState();
        $live = $this->replayer->live($initial, $steps);
        $replay = $this->replayer->execute($initial, $steps, $implementation);
        $liveReplayDifference = $this->pathDifference($live, $replay);
        $liveMatchesReplay = $liveReplayDifference === null;

        if ($splitPoints === null) {
            $splitPoints = range(0, $count);
        } else {
            $generated = [];

            foreach ($splitPoints as $split) {
                if (! is_int($split) || $split < 0 || $split > $count) {
                    throw new InvalidArgumentException("Invalid split point: " . (is_scalar($split) ? (string) $split : get_debug_type($split)));
                }

                if (in_array($split, $generated, true)) {
                    throw new InvalidArgumentException("Duplicate split point: {$split}");
                }

                $generated[] = $split;
            }

            sort($generated);
            $splitPoints = $generated;
        }

        $results = [];

        foreach ($splitPoints as $split) {
            $livePrefix = $split === 0 ? $initial : $live->steps[$split - 1]->state;
            $snapshot = $snapshots->capture($livePrefix);
            $restored = $snapshots->restore($snapshot);
            $suffix = array_slice($steps, $split);
            $snapshotPath = $this->replayer->execute($restored, $suffix, $implementation);
            $liveSuffix = array_slice($live->steps, $split);
            $suffixMatches = $this->stepListMatches($liveSuffix, $snapshotPath->steps);

            $results[] = new SplitComparisonResult(
                split: $split,
                livePrefixState: $livePrefix,
                restoredState: $restored,
                liveFinalState: $live->finalState,
                replayFinalState: $replay->finalState,
                snapshotFinalState: $snapshotPath->finalState,
                suffixPathMatchesLive: $suffixMatches,
            );
        }

        return new SplitComparisonReport(
            captured: $history->captured,
            commandCount: $count,
            splitPoints: $splitPoints,
            liveMatchesReplay: $liveMatchesReplay,
            liveReplayDifference: $liveReplayDifference,
            splits: $results,
            livePath: $live,
            replayPath: $replay,
        );
    }

    private function pathDifference(RefundPath $expected, RefundPath $observed): ?string
    {
        if (! $this->stepListMatches($expected->steps, $observed->steps)) {
            foreach ($expected->steps as $index => $step) {
                $observedStep = $observed->steps[$index] ?? null;

                if ($observedStep === null || $observedStep->kind !== $step->kind || ! $observedStep->state->equals($step->state)) {
                    return sprintf(
                        'step %d: live kind=%s refunded=%d; replay kind=%s refunded=%d',
                        $index,
                        $step->kind->value,
                        $step->state->refunded,
                        $observedStep?->kind->value ?? '<missing>',
                        $observedStep?->state->refunded ?? -1,
                    );
                }
            }
        }

        if (! $expected->finalState->equals($observed->finalState)) {
            return sprintf(
                'final state differs: live refunded=%d, replay refunded=%d',
                $expected->finalState->refunded,
                $observed->finalState->refunded,
            );
        }

        return null;
    }

    /**
     * @param  array<array-key, RefundPathStep>  $expected
     * @param  array<array-key, RefundPathStep>  $observed
     */
    private function stepListMatches(array $expected, array $observed): bool
    {
        if (count($expected) !== count($observed)) {
            return false;
        }

        $expected = array_values($expected);
        $observed = array_values($observed);

        foreach ($expected as $index => $step) {
            $other = $observed[$index] ?? null;

            if ($other === null || $other->kind !== $step->kind || ! $other->state->equals($step->state)) {
                return false;
            }
        }

        return true;
    }
}
