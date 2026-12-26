<?php

declare(strict_types=1);

namespace Example\Orders;

use InvalidArgumentException;
use JsonException;

/**
 * Loads a small order scenario fixture and compares an independent PHP order
 * service with transitions generated from the explicit stateful specification.
 */
final class OrderScenarioRunner
{
    /**
     * @return array{initial: OrderWorkflowState, scenarios: list<array{name: string, steps: list<string>}>}
     */
    public function loadFixture(string $path): array
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("Order scenario fixture not found: {$path}");
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid order scenario JSON: ' . $exception->getMessage(), 0, $exception);
        }

        if (! is_array($data)
            || ($data['format'] ?? null) !== 'pest-formal-order-scenarios'
            || ($data['version'] ?? null) !== 1
            || ! is_array($data['initial'] ?? null)
            || ! is_array($data['scenarios'] ?? null)) {
            throw new InvalidArgumentException('Unsupported order scenario fixture format.');
        }

        $initial = OrderWorkflowState::fromArray($data['initial'], 'initial');
        $scenarios = [];

        foreach ($data['scenarios'] as $index => $scenario) {
            if (! is_array($scenario) || ! is_string($scenario['name'] ?? null) || ! is_array($scenario['steps'] ?? null)) {
                throw new InvalidArgumentException("Invalid order scenario at index {$index}.");
            }

            $steps = [];

            foreach ($scenario['steps'] as $step) {
                if (! is_string($step)) {
                    throw new InvalidArgumentException("Scenario {$scenario['name']} steps must be action names.");
                }

                OrderAction::from($step);
                $steps[] = $step;
            }

            $scenarios[] = ['name' => $scenario['name'], 'steps' => $steps];
        }

        return ['initial' => $initial, 'scenarios' => $scenarios];
    }

    /**
     * @param  array{initial: OrderWorkflowState, scenarios: list<array{name: string, steps: list<string>}>}  $fixture
     */
    public function run(
        array $fixture,
        OrderService $service,
        ?string $fixturePath = null,
        ?string $variant = null,
    ): OrderConformanceReport {
        $specification = OrderMachine::specification($fixture['initial']);
        $stepCount = 0;

        foreach ($fixture['scenarios'] as $scenario) {
            $stepCount += count($scenario['steps']);
        }

        $passedSteps = 0;
        $passedScenarios = 0;
        $replay = sprintf(
            '%s %s --fixture=%s --variant=%s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../replay-orders.php'),
            escapeshellarg($fixturePath ?? 'scenarios/order-lifecycle.json'),
            escapeshellarg($variant ?? 'correct'),
        );

        foreach ($fixture['scenarios'] as $scenario) {
            $state = $fixture['initial'];

            foreach ($scenario['steps'] as $index => $actionName) {
                $action = OrderAction::from($actionName);
                $expectedTransition = $specification->transition($state, OrderMachine::command($action), 'accepted');
                $expectedState = $expectedTransition->state;
                $expectedEvent = $expectedTransition->events[0]->type;
                $observedEvent = $service->eventType($state, $action);
                $observedState = $service->apply($state, $action);

                if ($expectedEvent !== $observedEvent
                    || ! $expectedState instanceof OrderWorkflowState
                    || ! $expectedState->equals($observedState)) {
                    return new OrderConformanceReport(
                        count($fixture['scenarios']),
                        $stepCount,
                        $passedSteps,
                        [[
                            'scenario' => $scenario['name'],
                            'step' => $index,
                            'action' => $action->value,
                            'expectedEvent' => $expectedEvent,
                            'observedEvent' => $observedEvent,
                            'expectedState' => $expectedState->toArray(),
                            'observedState' => $observedState->toArray(),
                        ]],
                        $replay,
                        $passedScenarios,
                    );
                }

                $passedSteps++;
                $state = $observedState;
            }

            $passedScenarios++;
        }

        return new OrderConformanceReport(count($fixture['scenarios']), $stepCount, $passedSteps, [], $replay, $passedScenarios);
    }
}
