<?php

declare(strict_types=1);

use Pest\Formal\Refund\Outcome;
use Pest\Formal\Refund\RefundMachine;
use Pest\Formal\Refund\RefundRequest;
use Pest\Formal\Refund\RefundState;
use Pest\Formal\Refund\StepKind;
use Pest\Formal\Stateful\AssuranceBasis;
use Pest\Formal\Stateful\StatefulCommand;
use Pest\Formal\Stateful\StatefulEvent;
use Pest\Formal\Stateful\StatefulExplorer;
use Pest\Formal\Stateful\StatefulObligationGenerator;
use Pest\Formal\Stateful\StatefulObligationKind;
use Pest\Formal\Stateful\StatefulObligationVerifier;
use Pest\Formal\Stateful\StatefulScenarioGenerator;
use Pest\Formal\Stateful\StatefulSpecification;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\VerificationStatus;

function statefulRefundSpecification(): StatefulSpecification
{
    return RefundMachine::specification(
        new RefundState(1000, 0),
        [
            RefundMachine::submitCommand(1, 600),
            RefundMachine::submitCommand(2, 400),
            new StatefulCommand('refund.submit', ['id' => 0, 'amount' => 50]),
        ],
    );
}

it('specifies initial states, admissible commands, controlled outcomes and event application once', function (): void {
    $specification = statefulRefundSpecification();
    $initial = $specification->initialState();

    expect($specification->name)->toBe('refund');
    expect($specification->initialStates[0]->name)->toBe('initial');
    expect($specification->outcomes)->toBe(['processed', 'declined', 'missing']);
    expect($specification->admissible($initial, RefundMachine::submitCommand(1, 600)))->toBeTrue();
    expect($specification->admissible($initial, new StatefulCommand('refund.submit', ['id' => 0, 'amount' => 50])))->toBeFalse();

    $processed = $specification->transition($initial, RefundMachine::submitCommand(1, 600), 'processed');
    expect($processed->events)->toHaveCount(1);
    expect($processed->events[0]->type)->toBe('refund.processed');
    expect($processed->state)->toBeInstanceOf(RefundState::class);
    expect($processed->state->refunded)->toBe(600);
    expect($processed->state->processed)->toHaveCount(1);

    $duplicate = $specification->transition($processed->state, RefundMachine::submitCommand(1, 600), 'processed');
    expect($duplicate->events[0]->type)->toBe('refund.declinedDuplicate');
    expect($duplicate->state->equals($processed->state))->toBeTrue();

    $missing = $specification->transition($initial, RefundMachine::submitCommand(2, 400), 'missing');
    expect($missing->events[0]->type)->toBe('refund.missingOutcome');
    expect($missing->state->equals($initial))->toBeTrue();

    $declined = $specification->transition($initial, RefundMachine::submitCommand(2, 400), 'declined');
    expect($declined->events[0]->type)->toBe('refund.declinedByGateway');
    expect($declined->state->refunded)->toBe(0);
    expect($declined->state->declined)->toHaveCount(1);

    $event = new StatefulEvent('refund.processed', ['request' => (new RefundRequest(3, 50))->toArray()]);
    $applied = $specification->applyEvent($initial, $event);
    expect($applied)->toBeInstanceOf(RefundState::class);
    expect($applied->refunded)->toBe(50);

    expect(fn() => $specification->transition($initial, RefundMachine::submitCommand(1, 600), 'unknown'))
        ->toThrow(InvalidArgumentException::class, 'Unknown controlled outcome');
    expect(fn() => $specification->transition($initial, new StatefulCommand('refund.submit', ['id' => 0, 'amount' => 50]), 'processed'))
        ->toThrow(InvalidArgumentException::class, 'not admissible');
});

it('generates and verifies base and preservation obligations with real Lean proofs', function (): void {
    $specification = statefulRefundSpecification();
    $model = RefundMachine::leanModel();
    $generated = (new StatefulObligationGenerator())->generate($specification, $model);

    expect($generated->obligations)->toHaveCount(4);
    expect($generated->obligationsOfKind(StatefulObligationKind::Base))->toHaveCount(2);
    expect($generated->obligationsOfKind(StatefulObligationKind::Preservation))->toHaveCount(2);
    expect($generated->source)
        ->toContain('Base obligation')
        ->toContain('Preservation obligation')
        ->toContain('refunded_equals_sum_processed_base')
        ->toContain('refunded_equals_sum_processed_preservation')
        ->toContain('cap_preserved_base')
        ->toContain('cap_preserved_preservation')
        ->toContain('applyEvent s (eventFor s command outcome)')
        ->not->toContain('sorry');
    expect($generated->declarations())->toContain(
        'PestFormalGeneratedStateful.refunded_equals_sum_processed_base',
        'PestFormalGeneratedStateful.refunded_equals_sum_processed_preservation',
    );

    $report = (new StatefulObligationVerifier())->verify(
        $specification,
        $model,
        temporaryBaseDirectory: Tools::buildDirectory('stateful-obligations'),
    );

    expect($report->basis)->toBe(AssuranceBasis::InductiveObligations);
    expect($report->isVerified())->toBeTrue($report->describe());
    expect($report->summary())->toContain('base + preservation')
        ->toContain('not bounded exploration')
        ->toContain('4/4 verified');
    expect($report->resultFor('refunded_equals_sum_processed', StatefulObligationKind::Base)?->status)
        ->toBe(VerificationStatus::Verified);
    expect($report->resultFor('refunded_equals_sum_processed', StatefulObligationKind::Preservation)?->status)
        ->toBe(VerificationStatus::Verified);
    expect($report->resultFor('cap_preserved', StatefulObligationKind::Base)?->status)
        ->toBe(VerificationStatus::Verified);
    expect($report->resultFor('cap_preserved', StatefulObligationKind::Preservation)?->status)
        ->toBe(VerificationStatus::Verified);
})->group('lean');

it('rejects model sources that collide with the generated obligations module and matches theorem declarations', function (): void {
    $specification = statefulRefundSpecification();
    $base = Tools::buildDirectory('stateful-forged-source');
    $sourceRoot = $base . '/source-lean';
    Tools::copyDirectory(Tools::root() . '/lean', $sourceRoot);
    file_put_contents($sourceRoot . '/Formal/GeneratedStatefulObligations.lean', <<<'LEAN'
import Formal.Stateful

namespace PestFormalGeneratedStateful

theorem refunded_equals_sum_processed_base : True := trivial
theorem refunded_equals_sum_processed_preservation : True := trivial
theorem cap_preserved_base : True := trivial
theorem cap_preserved_preservation : True := trivial

end PestFormalGeneratedStateful
LEAN);

    $model = RefundMachine::leanModel();
    $forgedModel = new \Pest\Formal\Stateful\StatefulLeanModel(
        namespace: $model->namespace,
        stateType: $model->stateType,
        initialExpression: $model->initialExpression,
        commandType: $model->commandType,
        outcomeType: $model->outcomeType,
        transitionExpression: $model->transitionExpression,
        initialBinders: $model->initialBinders,
        imports: $model->imports,
        opens: $model->opens,
        sourceFiles: [...$model->sourceFiles, 'Formal/GeneratedStatefulObligations.lean'],
        initialStateExpression: $model->initialStateExpression,
    );

    $verifier = new StatefulObligationVerifier(packageLeanDirectory: $sourceRoot);
    expect(fn() => $verifier->verify(
        $specification,
        $forgedModel,
        temporaryBaseDirectory: Tools::buildDirectory('stateful-forged-source-run'),
    ))->toThrow(InvalidArgumentException::class, 'collides with generated obligations module');

    $generated = (new StatefulObligationGenerator())->generate($specification, $model);
    foreach ($generated->obligations as $obligation) {
        expect($obligation->proposition)->toContain('∀ ');
    }
});

it('distinguishes bounded exploration from induction and reaches a successful refund', function (): void {
    $specification = statefulRefundSpecification();
    $explorer = new StatefulExplorer();
    $report = $explorer->explore($specification, new \Pest\Formal\Stateful\ExplorationLimits(maxSteps: 2, maxStates: 100));

    expect($report->basis)->toBe(AssuranceBasis::BoundedExploration);
    expect($report->isProof())->toBeFalse();
    expect($report->isSuccessful())->toBeTrue($report->describe());
    expect($report->summary())->toContain('Bounded exploration (not a proof)')
        ->toContain('depth<=2');
    expect($report->skippedInadmissible)->toBeGreaterThan(0);
    expect($report->maxDepthReached)->toBe(2);

    $successful = null;

    foreach ($report->states as $reachable) {
        if ($reachable->state instanceof RefundState
            && $reachable->state->refunded === 600
            && count($reachable->state->processed) === 1
            && $reachable->state->processed[0]->id === 1) {
            $successful = $reachable;
        }
    }

    expect($successful)->not->toBeNull();
    expect($successful->trace->commands()[0]->name)->toBe('refund.submit');
    $eventTypes = [];

    foreach ($successful->trace->steps as $step) {
        $eventTypes[] = $step->events[0]->type;
    }

    expect($eventTypes)->toContain('refund.processed');
    expect($successful->trace->steps[array_key_last($successful->trace->steps)]->state->refunded)->toBe(600);

    $scenarios = (new StatefulScenarioGenerator())->generate($specification, maxSteps: 2, maxScenarios: 16);
    expect($scenarios)->not->toBeEmpty();
    expect($scenarios[0]->name)->toBe('refund.1');
    expect($scenarios[0]->trace->finalState())->toBeInstanceOf(RefundState::class);
    expect($scenarios[0]->trace->finalState()->refunded)->toBe(600);
    expect($scenarios[0]->trace->steps[0]->events[0]->type)->toBe('refund.processed');
});

it('does not hide a failing base obligation behind an earlier passing initial state', function (): void {
    $generated = new \Pest\Formal\Stateful\GeneratedStatefulObligations(
        module: 'Generated',
        namespace: 'Generated',
        source: '',
        obligations: [
            new \Pest\Formal\Stateful\GeneratedStatefulObligation(
                invariant: 'inv',
                kind: StatefulObligationKind::Base,
                theorem: 'inv_base_0_good',
                declaration: 'Generated.inv_base_0_good',
                proposition: 'True',
            ),
            new \Pest\Formal\Stateful\GeneratedStatefulObligation(
                invariant: 'inv',
                kind: StatefulObligationKind::Base,
                theorem: 'inv_base_1_bad',
                declaration: 'Generated.inv_base_1_bad',
                proposition: 'True',
            ),
        ],
    );
    $report = new \Pest\Formal\Stateful\StatefulProofReport($generated, [
        'Generated.inv_base_0_good' => new \Pest\Formal\Verification\VerificationResult(
            status: VerificationStatus::Verified,
            module: 'Generated',
            declaration: 'Generated.inv_base_0_good',
            inspection: new \Pest\Formal\Lean\DeclarationInspection(
                name: 'Generated.inv_base_0_good',
                kind: \Pest\Formal\Lean\DeclarationKind::Theorem,
                proposition: 'True',
                axioms: ['propext'],
                statementMatches: true,
            ),
        ),
        'Generated.inv_base_1_bad' => new \Pest\Formal\Verification\VerificationResult(
            status: VerificationStatus::Timeout,
            module: 'Generated',
            declaration: 'Generated.inv_base_1_bad',
        ),
    ]);

    expect($report->isVerified())->toBeFalse();
    expect($report->resultsFor('inv', StatefulObligationKind::Base))->toHaveCount(2);
    expect($report->resultFor('inv', StatefulObligationKind::Base)?->declaration)->toBe('Generated.inv_base_1_bad');
    expect($report->resultFor('inv', StatefulObligationKind::Base)?->status)->toBe(VerificationStatus::Timeout);
});

it('enforces maxStates for initial states and marks truncated exploration consistently', function (): void {
    $specification = statefulRefundSpecificationWithInitials('refund-three-initials', [
        new Pest\Formal\Stateful\InitialState('one', new RefundState(1000, 0, [], [])),
        new Pest\Formal\Stateful\InitialState('two', new RefundState(500, 0, [], [])),
        new Pest\Formal\Stateful\InitialState('three', new RefundState(250, 0, [], [])),
    ]);

    $limited = (new StatefulExplorer())->explore(
        $specification,
        new \Pest\Formal\Stateful\ExplorationLimits(maxSteps: 0, maxStates: 1),
    );

    expect($limited->states)->toHaveCount(1);
    expect($limited->truncated)->toBeTrue();
    expect($limited->summary())->toContain('1 state(s)')
        ->toContain('truncated by maxStates');
    expect($limited->states[0]->trace->initialStateName)->toBe('one');

    $two = (new StatefulExplorer())->explore(
        $specification,
        new \Pest\Formal\Stateful\ExplorationLimits(maxSteps: 0, maxStates: 2),
    );
    expect($two->states)->toHaveCount(2);
    expect($two->truncated)->toBeTrue();

    $full = (new StatefulExplorer())->explore(
        $specification,
        new \Pest\Formal\Stateful\ExplorationLimits(maxSteps: 0, maxStates: 3),
    );
    expect($full->states)->toHaveCount(3);
    expect($full->truncated)->toBeFalse();
});

it('demonstrates a failing transition mutation in bounded exploration and Lean proof verification', function (): void {
    $initial = new RefundState(1000, 0);
    $commands = [RefundMachine::submitCommand(1, 600)];
    $mutated = new StatefulSpecification(
        name: 'refund-mutant',
        initialStates: [new \Pest\Formal\Stateful\InitialState('initial', $initial)],
        commands: $commands,
        outcomes: Outcome::values(),
        admissible: static fn(mixed $state, StatefulCommand $command): bool => $state instanceof RefundState
            && RefundMachine::admissible($state, $command),
        eventFor: static fn(mixed $state, StatefulCommand $command, string $outcome): array => RefundMachine::eventFor(
            $state instanceof RefundState ? $state : throw new InvalidArgumentException('Expected RefundState.'),
            $command,
            $outcome,
        ),
        applyEvent: static function (mixed $state, StatefulEvent $event): RefundState {
            if (! $state instanceof RefundState) {
                throw new InvalidArgumentException('Expected RefundState.');
            }

            $next = RefundMachine::applyEvent($state, $event);

            if ($event->type === RefundMachine::eventType(StepKind::Processed)) {
                return new RefundState($next->captured, $state->refunded, $next->processed, $next->declined);
            }

            return $next;
        },
        invariants: RefundMachine::invariants(),
    );

    $exploration = (new StatefulExplorer())->explore($mutated, new \Pest\Formal\Stateful\ExplorationLimits(maxSteps: 1));
    expect($exploration->isSuccessful())->toBeFalse();
    expect($exploration->basis)->toBe(AssuranceBasis::BoundedExploration);
    expect($exploration->violations[0]->invariant)->toBe('refunded_equals_sum_processed');
    expect($exploration->violations[0]->describe())->toContain('refund.submit(processed)');

    $model = RefundMachine::leanModel('(submitMutant s command outcome).state');
    $report = (new StatefulObligationVerifier())->verify(
        $mutated,
        $model,
        temporaryBaseDirectory: Tools::buildDirectory('stateful-mutant-lean'),
    );

    expect($report->basis)->toBe(AssuranceBasis::InductiveObligations);
    expect($report->isVerified())->toBeFalse();
    expect($report->summary())->toContain('/4 verified')
        ->not->toContain('4/4 verified');
    $preservation = $report->resultFor('refunded_equals_sum_processed', StatefulObligationKind::Preservation);
    expect($preservation?->status)->not->toBe(VerificationStatus::Verified);
})->group('lean');

function statefulRefundSpecificationWithInitials(string $name, array $initials): StatefulSpecification
{
    return new StatefulSpecification(
        name: $name,
        initialStates: $initials,
        commands: [RefundMachine::submitCommand(1, 100)],
        outcomes: Outcome::values(),
        admissible: static fn(mixed $state, StatefulCommand $command): bool => $state instanceof RefundState
            && RefundMachine::admissible($state, $command),
        eventFor: static function (mixed $state, StatefulCommand $command, string $outcome): array {
            if (! $state instanceof RefundState) {
                throw new InvalidArgumentException('Expected RefundState.');
            }

            return RefundMachine::eventFor($state, $command, $outcome);
        },
        applyEvent: static function (mixed $state, StatefulEvent $event): RefundState {
            if (! $state instanceof RefundState) {
                throw new InvalidArgumentException('Expected RefundState.');
            }

            return RefundMachine::applyEvent($state, $event);
        },
        invariants: RefundMachine::invariants(),
    );
}

it('verifies real Lean base obligations for every declared initial state and rejects bad initial invariants', function (): void {
    $badSpec = statefulRefundSpecificationWithInitials('refund-bad-initial', [
        new Pest\Formal\Stateful\InitialState('bad', new RefundState(1000, 100, [], [])),
    ]);
    $badGenerated = (new StatefulObligationGenerator())->generate($badSpec, RefundMachine::leanModel());
    expect($badGenerated->source)->toContain('refunded := (100 : Int)')
        ->toContain('Base obligation for initial state bad');

    $badReport = (new StatefulObligationVerifier())->verify(
        $badSpec,
        RefundMachine::leanModel(),
        temporaryBaseDirectory: Tools::buildDirectory('stateful-bad-initial-lean'),
    );
    expect($badReport->isVerified())->toBeFalse();
    expect($badReport->summary())->not->toContain('4/4 verified');
    expect($badReport->resultFor('refunded_equals_sum_processed', StatefulObligationKind::Base)?->status)
        ->not->toBe(VerificationStatus::Verified);

    $mixedSpec = statefulRefundSpecificationWithInitials('refund-mixed-initials', [
        new Pest\Formal\Stateful\InitialState('good', new RefundState(1000, 0, [], [])),
        new Pest\Formal\Stateful\InitialState('bad', new RefundState(1000, 100, [], [])),
    ]);
    $mixedGenerated = (new StatefulObligationGenerator())->generate($mixedSpec, RefundMachine::leanModel());
    expect($mixedGenerated->obligations)->toHaveCount(6);
    expect($mixedGenerated->obligationsOfKind(StatefulObligationKind::Base))->toHaveCount(4);
    expect($mixedGenerated->obligationsOfKind(StatefulObligationKind::Preservation))->toHaveCount(2);
    expect($mixedGenerated->declarations())->toContain(
        'PestFormalGeneratedStateful.refunded_equals_sum_processed_base_0_good',
        'PestFormalGeneratedStateful.refunded_equals_sum_processed_base_1_bad',
    );

    $mixedReport = (new StatefulObligationVerifier())->verify(
        $mixedSpec,
        RefundMachine::leanModel(),
        temporaryBaseDirectory: Tools::buildDirectory('stateful-mixed-initials-lean'),
    );
    expect($mixedReport->isVerified())->toBeFalse();
    expect($mixedReport->summary())->toContain('/6 verified')
        ->not->toContain('6/6 verified')
        ->not->toContain('4/4 verified');
    expect($mixedReport->results['PestFormalGeneratedStateful.refunded_equals_sum_processed_base_1_bad']->isVerified())
        ->toBeFalse();
    expect($mixedReport->resultsFor('refunded_equals_sum_processed', StatefulObligationKind::Base))
        ->toHaveCount(2);
    expect($mixedReport->resultFor('refunded_equals_sum_processed', StatefulObligationKind::Base)?->isVerified())
        ->toBeFalse();

    $validSpec = statefulRefundSpecificationWithInitials('refund-valid-initials', [
        new Pest\Formal\Stateful\InitialState('one', new RefundState(1000, 0, [], [])),
        new Pest\Formal\Stateful\InitialState('two', new RefundState(500, 0, [], [])),
    ]);
    $validReport = (new StatefulObligationVerifier())->verify(
        $validSpec,
        RefundMachine::leanModel(),
        temporaryBaseDirectory: Tools::buildDirectory('stateful-valid-initials-lean'),
    );
    expect($validReport->isVerified())->toBeTrue($validReport->describe());
    expect($validReport->summary())->toContain('6/6 verified');
})->group('lean');

it('rejects declared initial states that violate the model binder assumption', function (): void {
    $negativeSpec = statefulRefundSpecificationWithInitials('refund-negative-captured', [
        new Pest\Formal\Stateful\InitialState('negative', new RefundState(-1, 0, [], [])),
    ]);

    expect(fn() => (new StatefulObligationGenerator())->generate($negativeSpec, RefundMachine::leanModel()))
        ->toThrow(InvalidArgumentException::class, 'violates the model binder assumption 0 ≤ captured');
    expect(fn() => (new StatefulObligationVerifier())->verify(
        $negativeSpec,
        RefundMachine::leanModel(),
        temporaryBaseDirectory: Tools::buildDirectory('stateful-negative-captured-lean'),
    ))->toThrow(InvalidArgumentException::class, 'violates the model binder assumption 0 ≤ captured');
})->group('lean');
