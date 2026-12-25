<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

/**
 * Independent optimized accounting path: duplicate IDs are checked through a
 * hash map and the running counter plus processed-amount total are maintained
 * incrementally instead of scanning all records on every step.
  * @api
  */
final class OptimizedRefundAccounting
{
    /**
     * @param  array<array-key, RefundStep>  $steps
     */
    public function replay(int $captured, array $steps): OptimizedAccountingResult
    {
        $runningTotal = 0;
        $processedTotal = 0;
        $processed = [];
        $declined = [];
        /** @var array<int, true> $seenIds */
        $seenIds = [];
        $path = [];

        foreach (array_values($steps) as $index => $step) {
            $request = $step->request;
            $outcome = $step->outcome;

            if (isset($seenIds[$request->id])) {
                $kind = StepKind::DeclinedDuplicate;
            } elseif ($request->amount <= 0) {
                $kind = StepKind::DeclinedInvalidAmount;
            } elseif (Int64::sumExceeds($runningTotal, $request->amount, $captured)) {
                $kind = StepKind::DeclinedExceedsCap;
            } elseif ($outcome === Outcome::Missing) {
                $kind = StepKind::MissingOutcome;
            } elseif ($outcome === Outcome::Declined) {
                $kind = StepKind::DeclinedByGateway;
                $declined[] = $request;
            } else {
                $kind = StepKind::Processed;
                $runningTotal = Int64::add($runningTotal, $request->amount, 'runningTotal');
                $processedTotal = Int64::add($processedTotal, $request->amount, 'processedTotal');
                $seenIds[$request->id] = true;
                $processed[] = $request;
            }

            $state = new RefundState($captured, $runningTotal, $processed, $declined);
            $path[] = new RefundPathStep($index, $request, $outcome, $kind, $state);
        }

        $final = new RefundState($captured, $runningTotal, $processed, $declined);

        return new OptimizedAccountingResult($final, $runningTotal, $processedTotal, $path);
    }
}
