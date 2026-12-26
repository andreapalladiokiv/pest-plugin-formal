<?php

declare(strict_types=1);

use Example\Orders\OrderAction;
use Example\Orders\OrderMachine;
use Example\Orders\OrderScenarioRunner;
use Example\Orders\OrderService;
use Example\Orders\OrderStatus;
use Example\Orders\OrderWorkflowState;
use Example\Orders\TerminalAllowingOrderService;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Dsl\VariableDeclaration;
use Pest\Formal\Property\PropertyVerifier;
use Pest\Formal\Stateful\ExplorationLimits;
use Pest\Formal\Stateful\InitialState;
use Pest\Formal\Stateful\StatefulEvent;
use Pest\Formal\Stateful\StatefulExplorer;
use Pest\Formal\Stateful\StatefulObligationVerifier;
use Pest\Formal\Stateful\StatefulScenarioGenerator;
use Pest\Formal\Stateful\StatefulSpecification;
use Pest\Formal\Verification\VerificationStatus;
use Symfony\Component\Process\Process;

use function Pest\Formal\finiteEnum;
use function Pest\Formal\prove;

function ordersBuildDirectory(string $name): string
{
    $directory = __DIR__ . '/../build/' . $name;

    if (! is_dir($directory) && ! mkdir($directory, 0o777, true) && ! is_dir($directory)) {
        throw new RuntimeException("Unable to create {$directory}");
    }

    return $directory;
}

function ordersFixturePath(): string
{
    return __DIR__ . '/../scenarios/order-lifecycle.json';
}

function runOrdersReplay(string $variant): Process
{
    $process = new Process([
        PHP_BINARY,
        __DIR__ . '/../replay-orders.php',
        '--fixture=' . ordersFixturePath(),
        '--variant=' . $variant,
    ], __DIR__ . '/..');
    $process->run();

    return $process;
}

prove('an order follows only the allowed status transitions')
    ->forAll(
        state: finiteEnum(OrderStatus::class),
        next: finiteEnum(OrderStatus::class),
    )
    ->assuming(
        fn($state, $next) => match ($state) {
            OrderStatus::Pending => $next === OrderStatus::Reserved,
            OrderStatus::Reserved => $next === OrderStatus::Paid,
            OrderStatus::Paid => $next === OrderStatus::Shipped,
            OrderStatus::Shipped => $next === OrderStatus::Delivered,
            OrderStatus::Delivered => false,
            OrderStatus::Cancelled => false,
        },
    )
    ->that(
        fn($state, $next)
            => $state !== OrderStatus::Delivered && $state !== OrderStatus::Cancelled,
    );

it('rejects non-exhaustive match closures and invalid terminal transition mutations', function (): void {
    $bindings = [
        VariableDeclaration::finiteEnum(OrderStatus::class)->bind('state'),
        VariableDeclaration::finiteEnum(OrderStatus::class)->bind('next'),
    ];

    $missingBranch = fn($state, $next) => match ($state) {
        OrderStatus::Pending => true,
        OrderStatus::Reserved => true,
        OrderStatus::Paid => true,
        OrderStatus::Shipped => true,
        OrderStatus::Delivered => true,
    };

    try {
        (new PropertyParser())->parse(
            'stale match without cancelled branch',
            $bindings,
            $missingBranch,
            fn($state, $next) => true,
        );
        $this->fail('Expected missing enum branch to be rejected.');
    } catch (ParseException $exception) {
        expect($exception->reason)->toContain('is not exhaustive')
            ->toContain('Cancelled')
            ->toContain('OrderStatus.php');
        expect($exception->span?->file)->toBe(__FILE__);
    }

    $invalidTransition = (new PropertyParser())->parse(
        'invalid terminal transition mutation',
        $bindings,
        fn($state, $next) => match ($state) {
            OrderStatus::Pending => $next === OrderStatus::Reserved,
            OrderStatus::Reserved => $next === OrderStatus::Paid,
            OrderStatus::Paid => $next === OrderStatus::Shipped,
            OrderStatus::Shipped => $next === OrderStatus::Delivered,
            OrderStatus::Delivered => $next === OrderStatus::Paid,
            OrderStatus::Cancelled => false,
        },
        fn($state, $next)
            => $state !== OrderStatus::Delivered && $state !== OrderStatus::Cancelled,
    );

    $result = (new PropertyVerifier())->verify(
        $invalidTransition,
        temporaryBaseDirectory: ordersBuildDirectory('invalid-terminal-proof'),
    );
    expect($result->isVerified())->toBeFalse();
    expect($result->status)->toBe(VerificationStatus::ProofFailed);
    expect($result->message)->toContain('Lean could not prove the generated obligation');
});

it('runs scenario conformance against the PHP service and catches terminal mutations from the CLI', function (): void {
    $runner = new OrderScenarioRunner();
    $fixture = $runner->loadFixture(ordersFixturePath());
    $correct = $runner->run($fixture, new OrderService(), ordersFixturePath(), 'correct');

    expect($correct->isSuccessful())->toBeTrue($correct->describe());
    expect($correct->scenarioCount)->toBe(4);
    expect($correct->passedScenarios)->toBe(4);
    expect($correct->stepCount)->toBe(19);
    expect($correct->passedSteps)->toBe(19);
    expect($correct->summary())->toBe('Order conformance: 4/4 scenarios, 19/19 steps passed, 0 failure(s)');

    $mutated = $runner->run($fixture, new TerminalAllowingOrderService(), ordersFixturePath(), 'terminal-mutation');
    expect($mutated->isSuccessful())->toBeFalse();
    expect($mutated->passedScenarios)->toBe(3);
    expect($mutated->failures)->toHaveCount(1);
    expect($mutated->failures[0]['scenario'])->toBe('rejected-terminal-pay');
    expect($mutated->failures[0]['step'])->toBe(4);
    expect($mutated->failures[0]['action'])->toBe('pay');
    expect($mutated->failures[0]['expectedEvent'])->toBe('order.rejected');
    expect($mutated->failures[0]['observedEvent'])->toBe('order.paid');
    expect($mutated->failures[0]['expectedState']['status'])->toBe('delivered');
    expect($mutated->failures[0]['observedState']['status'])->toBe('paid');
    expect($mutated->describe())->toContain('Scenario: rejected-terminal-pay')
        ->toContain('Step: 4')
        ->toContain('Replay: ');

    $okProcess = runOrdersReplay('correct');
    $okOutput = $okProcess->getOutput() . $okProcess->getErrorOutput();
    expect($okProcess->getExitCode())->toBe(0, $okOutput);
    expect($okOutput)->toContain('No divergence');
    expect($okOutput)->toContain('Order conformance: 4/4 scenarios, 19/19 steps passed');

    $badProcess = runOrdersReplay('terminal-mutation');
    $badOutput = $badProcess->getOutput() . $badProcess->getErrorOutput();
    expect($badProcess->getExitCode())->toBe(1, $badOutput);
    expect($badOutput)->toContain('Divergence reproduced');
    expect($badOutput)->toContain('Scenario: rejected-terminal-pay');
    expect($badOutput)->toContain('Expected: event=order.rejected');
    expect($badOutput)->toContain('Observed: event=order.paid');
});

it('rejects out-of-stock reservations consistently between the service and the model', function (): void {
    $initial = OrderWorkflowState::initial(0);
    $service = new OrderService();
    $action = OrderAction::Reserve;

    expect($service->eventType($initial, $action))->toBe('order.rejected');
    expect($service->apply($initial, $action)->equals($initial))->toBeTrue();

    $specification = OrderMachine::specification($initial);
    $transition = $specification->transition($initial, OrderMachine::command($action), 'accepted');
    expect($transition->events[0]->type)->toBe('order.rejected');
    expect($transition->state->equals($initial))->toBeTrue();
});

it('counts only scenarios completed before the first conformance failure', function (): void {
    $runner = new OrderScenarioRunner();
    $fixture = [
        'initial' => OrderWorkflowState::initial(5),
        'scenarios' => [
            ['name' => 'fails-first', 'steps' => ['reserve', 'pay', 'ship', 'deliver', 'pay']],
            ['name' => 'not-reached', 'steps' => ['reserve']],
        ],
    ];
    $report = $runner->run($fixture, new TerminalAllowingOrderService(), 'scenarios/order-lifecycle.json', 'terminal-mutation');

    expect($report->isSuccessful())->toBeFalse();
    expect($report->passedScenarios)->toBe(0);
    expect($report->summary())->toBe('Order conformance: 0/2 scenarios, 4/6 steps passed, 1 failure(s)');
});

it('verifies the order stateful invariants with real Lean base and preservation obligations', function (): void {
    $initial = OrderWorkflowState::initial(5);
    $specification = OrderMachine::specification($initial);
    $report = (new StatefulObligationVerifier(packageLeanDirectory: __DIR__ . '/../lean'))->verify(
        $specification,
        OrderMachine::leanModel(5),
        temporaryBaseDirectory: __DIR__ . '/../build/stateful-orders-proof',
    );

    expect($report->isVerified())->toBeTrue($report->describe());
    expect($report->summary())->toContain('6/6 verified')->toContain('not bounded exploration');
    expect($report->generated->source)
        ->toContain('s.stock + s.reserved + s.delivered = 5')
        ->toContain('s.delivered = 0 ∨ s.status = OrderStatus.delivered')
        ->toContain('s.reserved = 1')
        ->not->toContain('True := trivial');
})->group('lean');

it('explores the stateful order specification and catches a terminal mutation invariant violation', function (): void {
    $initial = OrderWorkflowState::initial(5);
    $specification = OrderMachine::specification($initial);
    $explorer = new StatefulExplorer();
    $report = $explorer->explore($specification, new ExplorationLimits(maxSteps: 4, maxStates: 100));

    expect($report->isSuccessful())->toBeTrue($report->describe());
    expect($report->isProof())->toBeFalse();
    expect($report->summary())->toContain('Bounded exploration (not a proof)');
    expect($report->states)->not->toBeEmpty();

    $statuses = [];
    foreach ($report->states as $reachable) {
        expect($reachable->state)->toBeInstanceOf(OrderWorkflowState::class);
        expect($reachable->state->totalUnits())->toBe(5);
        expect($specification->invariants[0]->holds($reachable->state))->toBeTrue();
        expect($specification->invariants[1]->holds($reachable->state))->toBeTrue();
        expect($specification->invariants[2]->holds($reachable->state))->toBeTrue();
        $statuses[] = $reachable->state->status;
    }

    expect($statuses)->toContain(OrderStatus::Delivered, OrderStatus::Cancelled);

    $scenarios = (new StatefulScenarioGenerator())->generate($specification, maxSteps: 2, maxScenarios: 12);
    expect($scenarios)->not->toBeEmpty();

    foreach ($scenarios as $scenario) {
        $state = $initial;
        $service = new OrderService();

        foreach ($scenario->trace->steps as $step) {
            $action = OrderMachine::actionFromCommand($step->command);
            $state = $service->apply($state, $action);
            expect($state->equals($step->state))->toBeTrue($scenario->name);
        }

        expect($state->equals($scenario->trace->finalState()))->toBeTrue();
    }

    $mutated = new StatefulSpecification(
        name: 'orders-terminal-mutation',
        initialStates: [new InitialState('initial', $initial)],
        commands: array_map(static fn(OrderAction $action) => OrderMachine::command($action), OrderAction::cases()),
        outcomes: ['accepted'],
        admissible: static fn(mixed $state, $command): bool => $state instanceof OrderWorkflowState
            && OrderMachine::admissible($state, $command),
        eventFor: static function (mixed $state, $command, string $outcome): array {
            if (! $state instanceof OrderWorkflowState) {
                throw new InvalidArgumentException('Expected OrderWorkflowState.');
            }

            return OrderMachine::eventFor($state, $command, $outcome);
        },
        applyEvent: static function (mixed $state, StatefulEvent $event): OrderWorkflowState {
            if (! $state instanceof OrderWorkflowState) {
                throw new InvalidArgumentException('Expected OrderWorkflowState.');
            }

            if ($state->status === OrderStatus::Delivered
                && $event->type === 'order.rejected'
                && ($event->payload['action'] ?? null) === 'pay') {
                return new OrderWorkflowState(OrderStatus::Paid, $state->stock, $state->reserved, $state->delivered);
            }

            return OrderMachine::applyEvent($state, $event);
        },
        invariants: OrderMachine::invariants(5),
    );

    $mutatedReport = $explorer->explore($mutated, new ExplorationLimits(maxSteps: 5, maxStates: 100));
    expect($mutatedReport->isSuccessful())->toBeFalse();
    expect($mutatedReport->violations[0]->invariant)->toBe('delivered_is_terminal_status');
    expect($mutatedReport->violations[0]->describe())->toContain('order.pay');
});
