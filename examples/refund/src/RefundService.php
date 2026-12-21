<?php

declare(strict_types=1);

namespace Example\Refund;

use Pest\Formal\Conformance\RefundExecution;
use Pest\Formal\Conformance\RefundImplementation;
use Pest\Formal\Refund\Outcome;
use Pest\Formal\Refund\RefundRequest;
use Pest\Formal\Refund\RefundState;
use Pest\Formal\Refund\StepKind;

/**
 * Independent PHP implementation for the standalone example. Deliberately does
 * not use the canonical event model from the package.
 */
class RefundService implements RefundImplementation
{
    public function submit(RefundState $state, RefundRequest $request, Outcome $outcome): RefundExecution
    {
        if ($this->hasProcessedId($state, $request->id)) {
            return new RefundExecution(StepKind::DeclinedDuplicate, $state);
        }

        if ($request->amount <= 0) {
            return new RefundExecution(StepKind::DeclinedInvalidAmount, $state);
        }

        if ($this->exceedsCap($state, $request)) {
            return new RefundExecution(StepKind::DeclinedExceedsCap, $state);
        }

        if ($outcome === Outcome::Missing) {
            return new RefundExecution(StepKind::MissingOutcome, $state);
        }

        if ($outcome === Outcome::Declined) {
            return new RefundExecution(
                StepKind::DeclinedByGateway,
                new RefundState(
                    $state->captured,
                    $state->refunded,
                    $state->processed,
                    [...$state->declined, $request],
                ),
            );
        }

        return new RefundExecution(
            StepKind::Processed,
            new RefundState(
                $state->captured,
                $this->nextRefunded($state, $request),
                [...$state->processed, $request],
                $state->declined,
            ),
        );
    }

    protected function hasProcessedId(RefundState $state, int $id): bool
    {
        foreach ($state->processed as $processed) {
            if ($processed->id === $id) {
                return true;
            }
        }

        return false;
    }

    protected function exceedsCap(RefundState $state, RefundRequest $request): bool
    {
        return $state->refunded + $request->amount > $state->captured;
    }

    protected function nextRefunded(RefundState $state, RefundRequest $request): int
    {
        return $state->refunded + $request->amount;
    }
}
