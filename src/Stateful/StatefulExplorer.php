<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

/**
 * Deterministic bounded exploration of a stateful specification. This checks
 * concrete traces up to a step/state bound; it is reported with the
 * BoundedExploration basis and is never presented as an inductive proof.
  * @api
  */
final class StatefulExplorer
{
    public function explore(
        StatefulSpecification $specification,
        ?ExplorationLimits $limits = null,
    ): ExplorationReport {
        $limits ??= new ExplorationLimits();
        $states = [];
        $violations = [];
        $visited = [];
        $queue = [];
        $exploredTransitions = 0;
        $skipped = 0;
        $maxDepth = 0;
        $truncated = false;

        foreach ($specification->initialStates as $initial) {
            $trace = new ExploredTrace($initial->name, $initial->state, []);
            $key = $initial->name . '|' . $this->stateKey($initial->state);
            $this->checkInvariants($specification, $initial->state, $trace, $violations);

            if (count($states) >= $limits->maxStates) {
                $truncated = true;

                continue;
            }

            $visited[$key] = true;
            $states[] = new ReachableState($initial->state, $trace);
            $queue[] = [$initial->name, $initial->state, $trace, 0];
        }

        $cursor = 0;

        while ($cursor < count($queue)) {
            [$initialName, $state, $trace, $depth] = $queue[$cursor];
            $cursor++;

            if ($depth >= $limits->maxSteps) {
                continue;
            }

            foreach ($specification->commands as $command) {
                if (! $specification->admissible($state, $command)) {
                    $skipped += count($specification->outcomes);

                    continue;
                }

                foreach ($specification->outcomes as $outcome) {
                    $transition = $specification->transition($state, $command, $outcome);
                    $exploredTransitions++;
                    $step = new ExploredStep($command, $outcome, $transition->events, $transition->state);
                    $nextTrace = new ExploredTrace($initialName, $trace->initialState, [...$trace->steps, $step]);
                    $nextDepth = $depth + 1;
                    $maxDepth = max($maxDepth, $nextDepth);

                    $this->checkInvariants($specification, $transition->state, $nextTrace, $violations);

                    $key = $initialName . '|' . $this->stateKey($transition->state);

                    if (isset($visited[$key])) {
                        continue;
                    }

                    if (count($states) >= $limits->maxStates) {
                        $truncated = true;

                        continue;
                    }

                    $visited[$key] = true;
                    $states[] = new ReachableState($transition->state, $nextTrace);

                    if ($nextDepth < $limits->maxSteps) {
                        $queue[] = [$initialName, $transition->state, $nextTrace, $nextDepth];
                    }
                }
            }
        }

        return new ExplorationReport(
            specification: $specification->name,
            limits: $limits,
            exploredTransitions: $exploredTransitions,
            skippedInadmissible: $skipped,
            maxDepthReached: $maxDepth,
            states: $states,
            violations: $violations,
            truncated: $truncated,
        );
    }

    /**
     * @param  list<InvariantViolation>  $violations
     */
    private function checkInvariants(
        StatefulSpecification $specification,
        mixed $state,
        ExploredTrace $trace,
        array &$violations,
    ): void {
        foreach ($specification->invariants as $invariant) {
            if (! $invariant->holds($state)) {
                $violations[] = new InvariantViolation($invariant->name, $trace, $state);
            }
        }
    }

    private function stateKey(mixed $state): string
    {
        try {
            return hash('sha256', serialize($state));
        } catch (\Throwable) {
            return get_debug_type($state) . ':' . json_encode($state, JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
    }
}
