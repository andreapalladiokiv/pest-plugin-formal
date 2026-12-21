<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Conformance\RefundExecution;
use Pest\Formal\Conformance\RefundImplementation;
use Pest\Formal\Stateful\InitialState;
use Pest\Formal\Stateful\StatefulCommand;
use Pest\Formal\Stateful\StatefulEvent;
use Pest\Formal\Stateful\StatefulInvariant;
use Pest\Formal\Stateful\StatefulLeanBinder;
use Pest\Formal\Stateful\StatefulLeanModel;
use Pest\Formal\Stateful\StatefulSpecification;

/**
 * Canonical PHP executable adapter for the refund transition system. It is a
 * model adapter, not an automatic translation of consumer PHP code (ADR 0001).
  * @api
  */
final class RefundMachine implements RefundImplementation
{
    public const string COMMAND_SUBMIT = 'refund.submit';

    public const string EVENT_PREFIX = 'refund.';

    /**
     * @param  list<StatefulCommand>  $commands
     * @param  list<string>|null  $outcomes
     * @param  list<StatefulInvariant>|null  $invariants
     */
    public static function specification(
        RefundState $initial,
        array $commands = [],
        ?array $outcomes = null,
        ?array $invariants = null,
    ): StatefulSpecification {
        return new StatefulSpecification(
            name: 'refund',
            initialStates: [new InitialState('initial', $initial)],
            commands: array_values($commands),
            outcomes: $outcomes ?? Outcome::values(),
            admissible: static fn (mixed $state, StatefulCommand $command): bool => $state instanceof RefundState
                && self::admissible($state, $command),
            eventFor: static function (mixed $state, StatefulCommand $command, string $outcome): array {
                if (! $state instanceof RefundState) {
                    throw new InvalidArgumentException('Refund stateful specification requires RefundState.');
                }

                return self::eventFor($state, $command, $outcome);
            },
            applyEvent: static function (mixed $state, StatefulEvent $event): RefundState {
                if (! $state instanceof RefundState) {
                    throw new InvalidArgumentException('Refund stateful specification requires RefundState.');
                }

                return self::applyEvent($state, $event);
            },
            invariants: $invariants ?? self::invariants(),
        );
    }

    public static function initialState(int $captured): RefundState
    {
        return new RefundState($captured, 0, [], []);
    }

    public static function submitCommand(int $id, int $amount): StatefulCommand
    {
        return new StatefulCommand(self::COMMAND_SUBMIT, ['id' => $id, 'amount' => $amount]);
    }

    public static function requestFromCommand(StatefulCommand $command): RefundRequest
    {
        if ($command->name !== self::COMMAND_SUBMIT) {
            throw new InvalidArgumentException("Unknown refund command: {$command->name}");
        }

        $id = $command->arguments['id'] ?? null;
        $amount = $command->arguments['amount'] ?? null;

        if (! is_int($id) || ! is_int($amount)) {
            throw new InvalidArgumentException('Refund command requires integer id and amount arguments.');
        }

        return new RefundRequest($id, $amount);
    }

    public static function admissible(RefundState $state, StatefulCommand $command): bool
    {
        if ($command->name !== self::COMMAND_SUBMIT) {
            return false;
        }

        return is_int($command->arguments['id'] ?? null)
            && is_int($command->arguments['amount'] ?? null)
            && $command->arguments['id'] > 0;
    }

    /**
     * @return list<StatefulEvent>
     */
    public static function eventFor(RefundState $state, StatefulCommand $command, string $outcome): array
    {
        $request = self::requestFromCommand($command);
        $controlled = Outcome::fromString($outcome);
        $kind = self::kindFor($state, $request, $controlled);

        return [new StatefulEvent(self::eventType($kind), ['request' => $request->toArray()])];
    }

    public static function applyEvent(RefundState $state, StatefulEvent $event): RefundState
    {
        if (! str_starts_with($event->type, self::EVENT_PREFIX)) {
            throw new InvalidArgumentException("Unknown refund event type: {$event->type}");
        }

        $kind = StepKind::fromString(substr($event->type, strlen(self::EVENT_PREFIX)));
        $payload = $event->payload['request'] ?? null;

        if (! is_array($payload)) {
            throw new InvalidArgumentException("Refund event {$event->type} requires a request payload.");
        }

        $request = RefundRequest::fromArray($payload, 'event.payload.request');

        return match ($kind) {
            StepKind::Processed => new RefundState(
                captured: $state->captured,
                refunded: Int64::add($state->refunded, $request->amount, 'refunded'),
                processed: [...$state->processed, $request],
                declined: $state->declined,
            ),
            StepKind::DeclinedByGateway => new RefundState(
                captured: $state->captured,
                refunded: $state->refunded,
                processed: $state->processed,
                declined: [...$state->declined, $request],
            ),
            StepKind::DeclinedDuplicate,
            StepKind::DeclinedInvalidAmount,
            StepKind::DeclinedExceedsCap,
            StepKind::MissingOutcome => $state,
        };
    }

    public static function eventType(StepKind $kind): string
    {
        return self::EVENT_PREFIX.$kind->value;
    }

    public static function kindFor(RefundState $state, RefundRequest $request, Outcome $outcome): StepKind
    {
        if (self::hasProcessedId($state, $request->id)) {
            return StepKind::DeclinedDuplicate;
        }

        if ($request->amount <= 0) {
            return StepKind::DeclinedInvalidAmount;
        }

        if (Int64::sumExceeds($state->refunded, $request->amount, $state->captured)) {
            return StepKind::DeclinedExceedsCap;
        }

        return match ($outcome) {
            Outcome::Missing => StepKind::MissingOutcome,
            Outcome::Declined => StepKind::DeclinedByGateway,
            Outcome::Processed => StepKind::Processed,
        };
    }

    public static function hasProcessedId(RefundState $state, int $id): bool
    {
        foreach ($state->processed as $processed) {
            if ($processed->id === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<RefundRequest>  $records
     */
    public static function sumProcessed(array $records): int
    {
        $total = 0;

        foreach ($records as $record) {
            $total = Int64::add($total, $record->amount, 'sumProcessed');
        }

        return $total;
    }

    /**
     * @return list<StatefulInvariant>
     */
    public static function invariants(): array
    {
        return [
            new StatefulInvariant(
                name: 'refunded_equals_sum_processed',
                predicate: static fn (mixed $state): bool => $state instanceof RefundState
                    && self::processedSumEquals($state->processed, $state->refunded),
                leanExpression: 's.refunded = sumProcessed s.processed',
                leanBaseProof: 'simp [initial, sumProcessed]',
                leanPreservationProof: "rw [eventFor_applyEvent_eq_submit]\nexact submit_refunded_eq_sum s command outcome h",
            ),
            new StatefulInvariant(
                name: 'cap_preserved',
                predicate: static fn (mixed $state): bool => $state instanceof RefundState
                    && $state->refunded >= 0
                    && $state->refunded <= $state->captured,
                leanExpression: '0 ≤ s.refunded ∧ s.refunded ≤ s.captured',
                leanBaseProof: "simp only [initial]\nconstructor <;> omega",
                leanPreservationProof: "rw [eventFor_applyEvent_eq_submit]\nexact submit_preserves_cap s command outcome h",
            ),
        ];
    }

    /**
     * @param  list<RefundRequest>  $records
     */
    private static function processedSumEquals(array $records, int $expected): bool
    {
        $total = BigInteger::zero();

        foreach ($records as $record) {
            $total = $total->add(BigInteger::fromInt($record->amount));
        }

        return $total->equals(BigInteger::fromInt($expected));
    }

    public static function leanModel(
        string $transitionExpression = '(applyEvent s (eventFor s command outcome))',
    ): StatefulLeanModel {
        return new StatefulLeanModel(
            namespace: 'Formal.Refund',
            stateType: 'RefundState',
            initialExpression: 'initial captured',
            commandType: 'RefundRequest',
            outcomeType: 'Outcome',
            transitionExpression: $transitionExpression,
            initialBinders: [new StatefulLeanBinder('captured', 'Int', '0 ≤ captured')],
            imports: ['Formal.Stateful'],
            opens: ['Formal.Refund'],
            sourceFiles: ['Formal/Refund.lean', 'Formal/Stateful.lean'],
            initialStateExpression: static fn (InitialState $initial): string => self::leanInitialStateExpression($initial),
        );
    }

    private static function leanInitialStateExpression(InitialState $initial): string
    {
        $state = $initial->state;

        if (! $state instanceof RefundState) {
            throw new InvalidArgumentException(
                "Initial state {$initial->name} requires a RefundState.",
            );
        }

        if ($state->captured < 0) {
            throw new InvalidArgumentException(
                "Initial state {$initial->name} violates the model binder assumption 0 ≤ captured (captured={$state->captured}).",
            );
        }

        if ($state->refunded === 0 && $state->processed === [] && $state->declined === []) {
            return 'initial '.$state->captured;
        }

        return sprintf(
            '({ captured := (%d : Int), refunded := (%d : Int), processed := %s, declined := %s } : RefundState)',
            $state->captured,
            $state->refunded,
            self::leanRequests($state->processed),
            self::leanRequests($state->declined),
        );
    }

    /**
     * @param  list<RefundRequest>  $requests
     */
    private static function leanRequests(array $requests): string
    {
        return '['.implode(', ', array_map(
            static fn (RefundRequest $request): string => sprintf(
                '{ id := (%d : Int), amount := (%d : Int) }',
                $request->id,
                $request->amount,
            ),
            $requests,
        )).']';
    }

    public function submit(RefundState $state, RefundRequest $request, Outcome $outcome): RefundExecution
    {
        $events = self::eventFor($state, self::submitCommand($request->id, $request->amount), $outcome->value);
        $event = $events[0];
        $kind = StepKind::fromString(substr($event->type, strlen(self::EVENT_PREFIX)));

        return new RefundExecution($kind, self::applyEvent($state, $event));
    }
}
