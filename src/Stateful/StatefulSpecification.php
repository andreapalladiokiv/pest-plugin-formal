<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

use Closure;
use InvalidArgumentException;

/**
 * One description of a transition system: initial states, admissible commands,
 * controlled outcomes, event generation and event application. The same object
 * drives bounded exploration/scenario generation and explicit Lean obligation
 * generation.
  * @api
  */
final class StatefulSpecification
{
    /** @var list<InitialState> */
    public readonly array $initialStates;

    /** @var list<string> */
    public readonly array $outcomes;

    /** @var list<StatefulInvariant> */
    public readonly array $invariants;

    /** @var list<StatefulCommand> */
    public readonly array $commands;

    /**
     * @param  list<mixed>  $initialStates
     * @param  list<mixed>  $commands
     * @param  list<mixed>  $outcomes
     * @param  Closure(mixed, StatefulCommand): bool  $admissible
     * @param  Closure(mixed, StatefulCommand, string): mixed  $eventFor
     * @param  Closure(mixed, StatefulEvent): mixed  $applyEvent
     * @param  list<mixed>  $invariants
     */
    public function __construct(
        public readonly string $name,
        array $initialStates,
        array $commands,
        array $outcomes,
        private readonly Closure $admissible,
        private readonly Closure $eventFor,
        private readonly Closure $applyEvent,
        array $invariants = [],
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Stateful specification name must not be empty.');
        }

        if ($initialStates === []) {
            throw new InvalidArgumentException('Stateful specification requires at least one initial state.');
        }

        $initialNames = [];
        $resolvedInitialStates = [];

        foreach ($initialStates as $initial) {
            if (! $initial instanceof InitialState) {
                throw new InvalidArgumentException('Initial states must be InitialState instances.');
            }

            if (isset($initialNames[$initial->name])) {
                throw new InvalidArgumentException("Duplicate initial state name: {$initial->name}");
            }

            $initialNames[$initial->name] = true;
            $resolvedInitialStates[] = $initial;
        }

        $this->initialStates = $resolvedInitialStates;
        $resolvedCommands = [];

        foreach ($commands as $command) {
            if (! $command instanceof StatefulCommand) {
                throw new InvalidArgumentException('Commands must be StatefulCommand instances.');
            }

            $resolvedCommands[] = $command;
        }

        $this->commands = $resolvedCommands;
        $resolvedOutcomes = [];

        foreach ($outcomes as $outcome) {
            if (! is_string($outcome) || trim($outcome) === '') {
                throw new InvalidArgumentException('Controlled outcomes must be non-empty strings.');
            }

            if (in_array($outcome, $resolvedOutcomes, true)) {
                throw new InvalidArgumentException("Duplicate controlled outcome: {$outcome}");
            }

            $resolvedOutcomes[] = $outcome;
        }

        if ($resolvedOutcomes === []) {
            throw new InvalidArgumentException('Stateful specification requires at least one controlled outcome.');
        }

        $this->outcomes = $resolvedOutcomes;

        $invariantNames = [];
        $resolvedInvariants = [];

        foreach ($invariants as $invariant) {
            if (! $invariant instanceof StatefulInvariant) {
                throw new InvalidArgumentException('Invariants must be StatefulInvariant instances.');
            }

            if (isset($invariantNames[$invariant->name])) {
                throw new InvalidArgumentException("Duplicate invariant name: {$invariant->name}");
            }

            $invariantNames[$invariant->name] = true;
            $resolvedInvariants[] = $invariant;
        }

        $this->invariants = $resolvedInvariants;
    }

    public function initialState(?string $name = null): mixed
    {
        if ($name === null) {
            return $this->initialStates[0]->state;
        }

        foreach ($this->initialStates as $initial) {
            if ($initial->name === $name) {
                return $initial->state;
            }
        }

        throw new InvalidArgumentException("Unknown initial state: {$name}");
    }

    public function admissible(mixed $state, StatefulCommand $command): bool
    {
        return ($this->admissible)($state, $command) === true;
    }

    /**
     * @return list<StatefulEvent>
     */
    public function eventsFor(mixed $state, StatefulCommand $command, string $outcome): array
    {
        $events = ($this->eventFor)($state, $command, $outcome);

        if ($events instanceof StatefulEvent) {
            $events = [$events];
        }

        if (! is_array($events)) {
            throw new InvalidArgumentException('Event generation must return a StatefulEvent or a list of StatefulEvent.');
        }

        $result = [];

        foreach ($events as $event) {
            if (! $event instanceof StatefulEvent) {
                throw new InvalidArgumentException('Event generation must return StatefulEvent instances.');
            }

            $result[] = $event;
        }

        return $result;
    }

    public function applyEvent(mixed $state, StatefulEvent $event): mixed
    {
        return ($this->applyEvent)($state, $event);
    }

    public function transition(mixed $state, StatefulCommand $command, string $outcome): StatefulTransition
    {
        if (! in_array($outcome, $this->outcomes, true)) {
            throw new InvalidArgumentException("Unknown controlled outcome: {$outcome}");
        }

        if (! $this->admissible($state, $command)) {
            throw new InvalidArgumentException("Command {$command->name} is not admissible in the current state.");
        }

        $events = $this->eventsFor($state, $command, $outcome);
        $next = $state;

        foreach ($events as $event) {
            $next = $this->applyEvent($next, $event);
        }

        return new StatefulTransition($command, $outcome, $events, $next);
    }

    public function withInvariant(StatefulInvariant $invariant): self
    {
        if (in_array($invariant->name, array_map(static fn (StatefulInvariant $existing): string => $existing->name, $this->invariants), true)) {
            throw new InvalidArgumentException("Duplicate invariant name: {$invariant->name}");
        }

        return new self(
            $this->name,
            $this->initialStates,
            $this->commands,
            $this->outcomes,
            $this->admissible,
            $this->eventFor,
            $this->applyEvent,
            [...$this->invariants, $invariant],
        );
    }
}
