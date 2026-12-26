<?php

declare(strict_types=1);

use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Refund\OptimizedRefundAccounting;
use Pest\Formal\Refund\Outcome;
use Pest\Formal\Refund\RefundMachine;
use Pest\Formal\Refund\RefundReplayer;
use Pest\Formal\Refund\RefundRequest;
use Pest\Formal\Refund\RefundSnapshot;
use Pest\Formal\Refund\RefundState;
use Pest\Formal\Refund\RefundStep;
use Pest\Formal\Refund\StepKind;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationStatus;

/**
 * @return list<RefundStep>
 */
function mixedRefundSteps(): array
{
    return [
        new RefundStep(new RefundRequest(1, 600), Outcome::Processed),
        new RefundStep(new RefundRequest(1, 600), Outcome::Processed),
        new RefundStep(new RefundRequest(2, 100), Outcome::Declined),
        new RefundStep(new RefundRequest(3, 50), Outcome::Missing),
        new RefundStep(new RefundRequest(3, 50), Outcome::Processed),
        new RefundStep(new RefundRequest(4, 351), Outcome::Processed),
    ];
}

it('proves replay, snapshot and optimized accounting paths agree in PHP for duplicates, declines and missing outcomes', function (): void {
    $steps = mixedRefundSteps();
    $replayer = new RefundReplayer();
    $implementation = new RefundMachine();
    $initial = RefundMachine::initialState(1000);
    $live = $replayer->live($initial, $steps);
    $full = $replayer->fullReplay(1000, $steps, $implementation);

    expect($live->kinds())->toBe([
        StepKind::Processed,
        StepKind::DeclinedDuplicate,
        StepKind::DeclinedByGateway,
        StepKind::MissingOutcome,
        StepKind::Processed,
        StepKind::DeclinedExceedsCap,
    ]);
    expect($full->kinds())->toBe($live->kinds());
    expect($full->finalState->refunded)->toBe(650);
    expect(count($full->finalState->processed))->toBe(2);
    expect(count($full->finalState->declined))->toBe(1);

    foreach ($full->steps as $step) {
        expect($step->state->refunded)->toBe(RefundMachine::sumProcessed($step->state->processed));
        expect($step->state->refunded)->toBeLessThanOrEqual($step->state->captured);
    }

    for ($split = 0; $split <= count($steps); $split++) {
        $splitReplay = $replayer->atSplit(1000, $steps, $split, $implementation);
        $expectedPrefix = $split === 0 ? $initial : $full->steps[$split - 1]->state;

        expect($splitReplay->restored->equals($expectedPrefix))->toBeTrue("split {$split} snapshot restore");
        expect($splitReplay->finalState()->equals($full->finalState))->toBeTrue("split {$split} suffix replay");
    }

    $optimized = (new OptimizedRefundAccounting())->replay(1000, $steps);
    expect($optimized->totalMatchesSum())->toBeTrue();
    expect($optimized->runningTotal)->toBe(650);
    expect($optimized->processedTotal)->toBe(650);
    expect($optimized->finalState->equals($full->finalState))->toBeTrue();
    expect(array_map(static fn($step) => $step->kind, $optimized->steps))->toBe($full->kinds());

    $snapshot = RefundSnapshot::capture($full->steps[2]->state);
    expect(RefundSnapshot::fromArray($snapshot->toArray())->equals($snapshot))->toBeTrue();
    expect($snapshot->restore()->equals($full->steps[2]->state))->toBeTrue();
    expect((new RefundState(1000, 0))->equals(new RefundState(1000, 0)))->toBeTrue();
});

it('verifies Lean event, snapshot, optimized replay and mixed-stream equivalence theorems', function (): void {
    $theorems = [
        'Formal.Refund.eventFor_applyEvent_eq_submit' => 'Formal.Stateful',
        'Formal.Refund.applyEvent_refunded_eq_sum' => 'Formal.Stateful',
        'Formal.Refund.reachable_successful_refund' => 'Formal.Stateful',
        'Formal.Refund.submitMutant_violates_running_total' => 'Formal.Stateful',
        'Formal.Refund.snapshot_replay_agrees' => 'Formal.Replay',
        'Formal.Refund.snapshot_restores_prefix' => 'Formal.Replay',
        'Formal.Refund.optimized_journal_agrees' => 'Formal.Replay',
        'Formal.Refund.optimized_running_total_eq_sum' => 'Formal.Replay',
        'Formal.Refund.mixed_outcomes_paths_agree' => 'Formal.Replay',
    ];
    $verifier = new TheoremVerifier();
    $projects = [];

    foreach ($theorems as $declaration => $module) {
        $project = $projects[$module] ??= new LeanProject(Tools::root(), $module);
        $result = $verifier->verify($project, $declaration);

        expect($result->status)->toBe(VerificationStatus::Verified, $declaration . ': ' . $result->describe());
        expect($result->isVerified())->toBeTrue($declaration);
        expect($result->disallowedAxioms)->toBe([], $declaration);
    }

    $snapshot = $verifier->verify(new LeanProject(Tools::root(), 'Formal.Replay'), 'Formal.Refund.snapshot_replay_agrees');
    $optimized = $verifier->verify(new LeanProject(Tools::root(), 'Formal.Replay'), 'Formal.Refund.optimized_journal_agrees');
    expect($snapshot->inspection?->proposition)->toContain('replayFromSnapshot')
        ->toContain('replayHistory')
        ->toContain('pre ++ suffix');
    expect($optimized->inspection?->proposition)->toContain('optimizedHistory');
})->group('lean');

it('documents valid-stream assumptions for the replay equivalence', function (): void {
    $docs = (string) file_get_contents(Tools::root() . '/docs/stateful.md');

    expect($docs)->toContain('Valid-stream assumptions')
        ->toContain('captured')
        ->toContain('duplicate')
        ->toContain('declined')
        ->toContain('missing')
        ->toContain('snapshot')
        ->toContain('optimized');
});

it('handles signed 64-bit boundary sums exactly in refund machine and optimized accounting', function (): void {
    $machine = new RefundMachine();
    $overflowState = new RefundState(PHP_INT_MAX, PHP_INT_MAX - 1);
    $overRequest = new RefundRequest(1, 2);

    expect(RefundMachine::kindFor($overflowState, $overRequest, Outcome::Processed))
        ->toBe(StepKind::DeclinedExceedsCap);

    $execution = $machine->submit($overflowState, $overRequest, Outcome::Processed);
    expect($execution->kind)->toBe(StepKind::DeclinedExceedsCap);
    expect($execution->state->equals($overflowState))->toBeTrue();

    $steps = [
        new RefundStep(new RefundRequest(1, PHP_INT_MAX - 1), Outcome::Processed),
        new RefundStep(new RefundRequest(2, 2), Outcome::Processed),
    ];
    $optimized = (new OptimizedRefundAccounting())->replay(PHP_INT_MAX, $steps);
    expect(array_map(static fn($step): StepKind => $step->kind, $optimized->steps))
        ->toBe([StepKind::Processed, StepKind::DeclinedExceedsCap]);
    expect($optimized->runningTotal)->toBe(PHP_INT_MAX - 1);
    expect($optimized->processedTotal)->toBe(PHP_INT_MAX - 1);
    expect($optimized->totalMatchesSum())->toBeTrue();
    expect($optimized->finalState->equals(
        new RefundState(PHP_INT_MAX, PHP_INT_MAX - 1, [new RefundRequest(1, PHP_INT_MAX - 1)], []),
    ))->toBeTrue();

    $fitState = new RefundState(PHP_INT_MAX, 0);
    $fitRequest = new RefundRequest(1, PHP_INT_MAX);
    $fitExecution = $machine->submit($fitState, $fitRequest, Outcome::Processed);
    expect($fitExecution->kind)->toBe(StepKind::Processed);
    expect($fitExecution->state->refunded)->toBe(PHP_INT_MAX);
    $fitOptimized = (new OptimizedRefundAccounting())->replay(
        PHP_INT_MAX,
        [new RefundStep($fitRequest, Outcome::Processed)],
    );
    expect($fitOptimized->steps[0]->kind)->toBe(StepKind::Processed);
    expect($fitOptimized->runningTotal)->toBe(PHP_INT_MAX);
    expect($fitOptimized->finalState->equals($fitExecution->state))->toBeTrue();

    $negativeCaptured = new RefundState(PHP_INT_MIN, PHP_INT_MIN);
    expect(RefundMachine::kindFor($negativeCaptured, new RefundRequest(1, 1), Outcome::Processed))
        ->toBe(StepKind::DeclinedExceedsCap);
    $negativeOptimized = (new OptimizedRefundAccounting())->replay(
        PHP_INT_MIN,
        [new RefundStep(new RefundRequest(1, 1), Outcome::Processed)],
    );
    expect($negativeOptimized->steps[0]->kind)->toBe(StepKind::DeclinedExceedsCap);
    expect($negativeOptimized->finalState->equals(new RefundState(PHP_INT_MIN, 0)))->toBeTrue();

    $mixedState = new RefundState(PHP_INT_MAX, PHP_INT_MIN);
    $mixedRequest = new RefundRequest(1, PHP_INT_MAX);
    expect(RefundMachine::kindFor($mixedState, $mixedRequest, Outcome::Processed))
        ->toBe(StepKind::Processed);
    $mixedExecution = $machine->submit($mixedState, $mixedRequest, Outcome::Processed);
    expect($mixedExecution->kind)->toBe(StepKind::Processed);
    expect($mixedExecution->state->refunded)->toBe(-1);
    expect(array_map(static fn(RefundRequest $request): array => $request->toArray(), $mixedExecution->state->processed))
        ->toBe([$mixedRequest->toArray()]);

    expect(RefundMachine::kindFor(
        new RefundState(PHP_INT_MAX, PHP_INT_MAX),
        new RefundRequest(1, 0),
        Outcome::Processed,
    ))->toBe(StepKind::DeclinedInvalidAmount);

    $overflowEvent = new Pest\Formal\Stateful\StatefulEvent(
        RefundMachine::eventType(StepKind::Processed),
        ['request' => (new RefundRequest(1, 1))->toArray()],
    );
    expect(fn() => RefundMachine::applyEvent(new RefundState(PHP_INT_MAX, PHP_INT_MAX), $overflowEvent))
        ->toThrow(InvalidArgumentException::class, 'Checked 64-bit addition overflowed');
    expect(fn() => RefundMachine::sumProcessed([
        new RefundRequest(1, PHP_INT_MAX),
        new RefundRequest(2, 1),
    ]))->toThrow(InvalidArgumentException::class, 'Checked 64-bit addition overflowed');
    expect(RefundMachine::invariants()[0]->holds(
        new RefundState(PHP_INT_MAX, 0, [new RefundRequest(1, PHP_INT_MAX), new RefundRequest(2, 1)]),
    ))->toBeFalse();
});

it('normalizes associative step and state collections to stable lists at replay boundaries', function (): void {
    $machine = new RefundMachine();
    $replayer = new RefundReplayer();
    $initial = RefundMachine::initialState(1000);
    $step = new RefundStep(new RefundRequest(1, 100), Outcome::Processed);
    $second = new RefundStep(new RefundRequest(2, 50), Outcome::Processed);

    $executed = $replayer->execute($initial, [5 => $step], $machine);
    expect($executed->steps[0]->index)->toBe(0);

    $live = $replayer->live($initial, [5 => $step]);
    expect($live->steps[0]->index)->toBe(0);

    $split = $replayer->atSplit(1000, [5 => $step, 'second' => $second], 1, $machine);
    expect(array_map(static fn($pathStep): int => $pathStep->index, $split->prefix->steps))->toBe([0]);
    expect(array_map(static fn($pathStep): int => $pathStep->index, $split->suffix->steps))->toBe([0]);
    expect($split->finalState()->refunded)->toBe(150);

    $optimized = (new OptimizedRefundAccounting())->replay(1000, [5 => $step]);
    expect($optimized->steps[0]->index)->toBe(0);

    $processed = new RefundRequest(1, 100);
    $declined = new RefundRequest(2, 50);
    $state = new RefundState(10, 5, [3 => $processed], [7 => $declined]);
    $serialized = $state->toArray();

    expect(array_is_list($serialized['processed']))->toBeTrue();
    expect(array_is_list($serialized['declined']))->toBeTrue();
    expect($serialized['processed'])->toBe([$processed->toArray()]);
    expect($serialized['declined'])->toBe([$declined->toArray()]);
    expect(json_encode($serialized, JSON_THROW_ON_ERROR))->toContain('"processed":[')->not->toContain('"processed":{"');

    $snapshot = RefundSnapshot::capture($state);
    $snapshotData = $snapshot->toArray();
    expect(array_is_list($snapshotData['processed']))->toBeTrue();
    expect(array_is_list($snapshotData['declined']))->toBeTrue();
    expect(array_is_list($snapshot->restore()->processed))->toBeTrue();
    expect(array_is_list($snapshot->restore()->declined))->toBeTrue();
    expect(RefundSnapshot::fromArray($snapshotData)->equals($snapshot))->toBeTrue();
});
