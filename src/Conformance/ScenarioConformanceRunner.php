<?php

declare(strict_types=1);

namespace Pest\Formal\Conformance;

use Closure;
use Pest\Formal\Refund\Scenario;
use Pest\Formal\Refund\ScenarioFixture;
use Pest\Formal\Refund\ScenarioStep;

/**
 * Replays generated scenarios against an independent PHP implementation and
 * reports the first divergence. Conformance counts are kept separate from
 * Lean theorem verification results.
  * @api
  */
final class ScenarioConformanceRunner
{
    /**
     * @param  (Closure(int, Scenario, ScenarioStep, ?string): string)|null  $replayCommandBuilder
     */
    public function __construct(
        private readonly ?Closure $replayCommandBuilder = null,
    ) {}

    public function run(
        ScenarioFixture $fixture,
        RefundImplementation $implementation,
        ?string $fixturePath = null,
    ): ConformanceReport {
        $scenarioCount = count($fixture->scenarios);
        $stepCount = 0;

        foreach ($fixture->scenarios as $scenario) {
            $stepCount += count($scenario->steps);
        }

        $completedScenarios = 0;
        $checkedSteps = 0;
        $passedSteps = 0;

        foreach ($fixture->scenarios as $scenario) {
            $state = $scenario->initialState;

            foreach ($scenario->steps as $step) {
                $checkedSteps++;

                try {
                    $execution = $implementation->submit($state, $step->request, $step->outcome);
                } catch (\Throwable $exception) {
                    $replayCommand = $this->replayCommand($fixture->seed, $scenario, $step, $fixturePath);
                    $failure = new ConformanceFailure(
                        seed: $fixture->seed,
                        scenario: $scenario->name,
                        step: $step->index,
                        request: $step->request,
                        outcome: $step->outcome,
                        expectedKind: $step->expectedKind,
                        expectedState: $step->expectedState,
                        observedKind: null,
                        observedState: null,
                        replayCommand: $replayCommand,
                        observedError: $exception::class . ': ' . $exception->getMessage(),
                    );

                    return new ConformanceReport(
                        seed: $fixture->seed,
                        scenarioCount: $scenarioCount,
                        stepCount: $stepCount,
                        completedScenarios: $completedScenarios,
                        checkedSteps: $checkedSteps,
                        passedSteps: $passedSteps,
                        failedSteps: 1,
                        failures: [$failure],
                    );
                }

                if ($execution->kind !== $step->expectedKind || ! $execution->state->equals($step->expectedState)) {
                    $replayCommand = $this->replayCommand($fixture->seed, $scenario, $step, $fixturePath);
                    $failure = new ConformanceFailure(
                        seed: $fixture->seed,
                        scenario: $scenario->name,
                        step: $step->index,
                        request: $step->request,
                        outcome: $step->outcome,
                        expectedKind: $step->expectedKind,
                        expectedState: $step->expectedState,
                        observedKind: $execution->kind,
                        observedState: $execution->state,
                        replayCommand: $replayCommand,
                    );

                    return new ConformanceReport(
                        seed: $fixture->seed,
                        scenarioCount: $scenarioCount,
                        stepCount: $stepCount,
                        completedScenarios: $completedScenarios,
                        checkedSteps: $checkedSteps,
                        passedSteps: $passedSteps,
                        failedSteps: 1,
                        failures: [$failure],
                    );
                }

                $passedSteps++;
                $state = $execution->state;
            }

            $completedScenarios++;
        }

        return new ConformanceReport(
            seed: $fixture->seed,
            scenarioCount: $scenarioCount,
            stepCount: $stepCount,
            completedScenarios: $completedScenarios,
            checkedSteps: $checkedSteps,
            passedSteps: $passedSteps,
            failedSteps: 0,
            failures: [],
        );
    }

    private function replayCommand(int $seed, Scenario $scenario, ScenarioStep $step, ?string $fixturePath): string
    {
        if ($this->replayCommandBuilder !== null) {
            return ($this->replayCommandBuilder)($seed, $scenario, $step, $fixturePath);
        }

        $pest = $_SERVER['argv'][0] ?? 'vendor/bin/pest';

        return sprintf(
            '%s %s --colors=never --filter=%s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($pest),
            escapeshellarg($scenario->name),
        );
    }
}
