<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;
use Pest\Formal\Conformance\RefundImplementation;
use Pest\Formal\Stateful\StatefulEvent;
use Pest\Formal\Stateful\StatefulSpecification;

/**
 * Executes refund histories through the independent PHP implementation,
 * reconstructs a snapshot at a split and replays the suffix. All paths are
 * deterministic and keep step kind plus state for comparison.
  * @api
  */
final class RefundReplayer
{
    public function __construct(
        private readonly SnapshotStore $snapshots = new RefundSnapshotStore(),
    ) {}

    /**
     * @param  array<array-key, RefundStep>  $steps
     */
    public function execute(
        RefundState $initial,
        array $steps,
        RefundImplementation $implementation,
    ): RefundPath {
        $state = $initial;
        $path = [];

        foreach (array_values($steps) as $index => $step) {
            $execution = $implementation->submit($state, $step->request, $step->outcome);
            $state = $execution->state;
            $path[] = new RefundPathStep(
                index: $index,
                request: $step->request,
                outcome: $step->outcome,
                kind: $execution->kind,
                state: $state,
            );
        }

        return new RefundPath($initial, $path, $state);
    }

    /**
     * @param  array<array-key, RefundStep>  $steps
     */
    public function fullReplay(
        int $captured,
        array $steps,
        RefundImplementation $implementation,
    ): RefundPath {
        return $this->execute(RefundMachine::initialState($captured), $steps, $implementation);
    }

    /**
     * @param  array<array-key, RefundStep>  $suffix
     */
    public function fromSnapshot(
        RefundSnapshot $snapshot,
        array $suffix,
        RefundImplementation $implementation,
    ): RefundPath {
        return $this->execute($this->snapshots->restore($snapshot), $suffix, $implementation);
    }

    /**
     * Replays the prefix through the implementation, captures a snapshot,
     * restores it and replays the remaining suffix.
     *
     * @param  array<array-key, RefundStep>  $steps
     */
    public function atSplit(
        int $captured,
        array $steps,
        int $split,
        RefundImplementation $implementation,
    ): RefundSplitReplay {
        $steps = array_values($steps);

        if ($split < 0 || $split > count($steps)) {
            throw new InvalidArgumentException("Split {$split} is outside 0.." . count($steps) . '.');
        }

        $initial = RefundMachine::initialState($captured);
        $prefixPath = $this->execute($initial, array_slice($steps, 0, $split), $implementation);
        $snapshot = $this->snapshots->capture($prefixPath->finalState);
        $restored = $this->snapshots->restore($snapshot);
        $suffixPath = $this->execute($restored, array_slice($steps, $split), $implementation);

        return new RefundSplitReplay($split, $prefixPath, $snapshot, $restored, $suffixPath);
    }

    /**
     * Live event-application path through the stateful specification.
     *
     * @param  array<array-key, RefundStep>  $steps
     */
    public function live(
        RefundState $initial,
        array $steps,
        ?StatefulSpecification $specification = null,
    ): RefundPath {
        $specification ??= RefundMachine::specification($initial);
        $state = $initial;
        $path = [];

        foreach (array_values($steps) as $index => $step) {
            $command = RefundMachine::submitCommand($step->request->id, $step->request->amount);
            $transition = $specification->transition($state, $command, $step->outcome->value);
            $event = $transition->events[0] ?? null;

            if (! $event instanceof StatefulEvent) {
                throw new InvalidArgumentException('Live refund transition produced no event.');
            }

            $kind = StepKind::fromString(substr($event->type, strlen(RefundMachine::EVENT_PREFIX)));
            $state = $transition->state;
            $path[] = new RefundPathStep(
                index: $index,
                request: $step->request,
                outcome: $step->outcome,
                kind: $kind,
                state: $state,
            );
        }

        return new RefundPath($initial, $path, $state);
    }
}
