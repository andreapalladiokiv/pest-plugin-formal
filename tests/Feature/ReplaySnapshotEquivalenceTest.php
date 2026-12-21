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
    $replayer = new RefundReplayer;
    $implementation = new RefundMachine;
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

    $optimized = (new OptimizedRefundAccounting)->replay(1000, $steps);
    expect($optimized->totalMatchesSum())->toBeTrue();
    expect($optimized->runningTotal)->toBe(650);
    expect($optimized->processedTotal)->toBe(650);
    expect($optimized->finalState->equals($full->finalState))->toBeTrue();
    expect(array_map(static fn ($step) => $step->kind, $optimized->steps))->toBe($full->kinds());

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
    $verifier = new TheoremVerifier;
    $projects = [];

    foreach ($theorems as $declaration => $module) {
        $project = $projects[$module] ??= new LeanProject(Tools::root(), $module);
        $result = $verifier->verify($project, $declaration);

        expect($result->status)->toBe(VerificationStatus::Verified, $declaration.': '.$result->describe());
        expect($result->isVerified())->toBeTrue($declaration);
        expect($result->disallowedAxioms)->toBe([], $declaration);
    }

    $snapshot = $verifier->verify(new LeanProject(Tools::root(), 'Formal.Replay'), 'Formal.Refund.snapshot_replay_agrees');
    $optimized = $verifier->verify(new LeanProject(Tools::root(), 'Formal.Replay'), 'Formal.Refund.optimized_journal_agrees');
    expect($snapshot->inspection?->proposition)->toContain('replayFromSnapshot')
        ->toContain('replayHistory')
        ->toContain('pre ++ suffix');
    expect($optimized->inspection?->proposition)->toContain('optimizedHistory');
});

it('documents valid-stream assumptions for the replay equivalence', function (): void {
    $docs = (string) file_get_contents(Tools::root().'/docs/stateful.md');

    expect($docs)->toContain('Valid-stream assumptions')
        ->toContain('captured')
        ->toContain('duplicate')
        ->toContain('declined')
        ->toContain('missing')
        ->toContain('snapshot')
        ->toContain('optimized');
});
