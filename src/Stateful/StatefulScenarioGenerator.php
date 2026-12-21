<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

use InvalidArgumentException;

/**
 * Generates deterministic bounded scenarios from the same stateful
 * specification used by the explorer and Lean obligation generator.
  * @api
  */
final class StatefulScenarioGenerator
{
    /**
     * @return list<StatefulScenario>
     */
    public function generate(
        StatefulSpecification $specification,
        int $maxSteps = 3,
        int $maxScenarios = 32,
    ): array {
        if ($maxSteps < 1) {
            throw new InvalidArgumentException('Scenario generation maxSteps must be at least 1.');
        }

        if ($maxScenarios < 1) {
            throw new InvalidArgumentException('Scenario generation maxScenarios must be at least 1.');
        }

        $scenarios = [];
        $queue = [];

        foreach ($specification->initialStates as $initial) {
            $queue[] = [$initial->name, $initial->state, new ExploredTrace($initial->name, $initial->state, []), 0];
        }

        $cursor = 0;

        while ($cursor < count($queue) && count($scenarios) < $maxScenarios) {
            [$initialName, $state, $trace, $depth] = $queue[$cursor];
            $cursor++;

            if ($depth >= $maxSteps) {
                continue;
            }

            foreach ($specification->commands as $command) {
                if (! $specification->admissible($state, $command)) {
                    continue;
                }

                foreach ($specification->outcomes as $outcome) {
                    if (count($scenarios) >= $maxScenarios) {
                        break 2;
                    }

                    $transition = $specification->transition($state, $command, $outcome);
                    $step = new ExploredStep($command, $outcome, $transition->events, $transition->state);
                    $nextTrace = new ExploredTrace($initialName, $trace->initialState, [...$trace->steps, $step]);
                    $scenarios[] = new StatefulScenario(
                        sprintf('%s.%d', $specification->name, count($scenarios) + 1),
                        $nextTrace,
                    );

                    if ($depth + 1 < $maxSteps) {
                        $queue[] = [$initialName, $transition->state, $nextTrace, $depth + 1];
                    }
                }
            }
        }

        return $scenarios;
    }
}
