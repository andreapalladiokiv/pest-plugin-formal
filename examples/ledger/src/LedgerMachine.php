<?php

declare(strict_types=1);

namespace Example\Ledger;

use InvalidArgumentException;
use Pest\Formal\Stateful\InitialState;
use Pest\Formal\Stateful\StatefulCommand;
use Pest\Formal\Stateful\StatefulEvent;
use Pest\Formal\Stateful\StatefulInvariant;
use Pest\Formal\Stateful\StatefulLeanModel;
use Pest\Formal\Stateful\StatefulSpecification;

/**
 * Explicit stateful adapter for the ledger. The same command/event rules drive
 * bounded exploration, scenario generation and PHP conformance.
 */
final class LedgerMachine
{
    public const string COMMAND = 'ledger.post';

    public const string EVENT_PREFIX = 'ledger.';

    public static function command(LedgerStep $step): StatefulCommand
    {
        return new StatefulCommand(self::COMMAND, $step->toArray());
    }

    public static function stepFromCommand(StatefulCommand $command): LedgerStep
    {
        if ($command->name !== self::COMMAND) {
            throw new InvalidArgumentException("Unknown ledger command: {$command->name}");
        }

        return LedgerStep::fromArray($command->arguments, 'command.arguments');
    }

    public static function admissible(LedgerState $state, StatefulCommand $command): bool
    {
        try {
            self::stepFromCommand($command);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    public static function statusFor(LedgerState $state, LedgerStep $step): PostingStatus
    {
        if ($step->id <= 0) {
            return PostingStatus::DeclinedInvalidId;
        }

        if ($state->hasTransaction($step->id)) {
            return PostingStatus::DeclinedDuplicate;
        }

        if (! $step->amount->isPositive()) {
            return PostingStatus::DeclinedInvalidAmount;
        }

        if ($step->source === $step->destination) {
            return PostingStatus::DeclinedSameAccount;
        }

        return PostingStatus::Posted;
    }

    /**
     * @return list<StatefulEvent>
     */
    public static function eventFor(LedgerState $state, StatefulCommand $command, string $outcome): array
    {
        $step = self::stepFromCommand($command);
        $status = self::statusFor($state, $step);

        return [new StatefulEvent(self::EVENT_PREFIX . $status->value, [
            'step' => $step->toArray(),
            'status' => $status->value,
        ])];
    }

    public static function applyEvent(LedgerState $state, StatefulEvent $event): LedgerState
    {
        if (! str_starts_with($event->type, self::EVENT_PREFIX)) {
            throw new InvalidArgumentException("Unknown ledger event type: {$event->type}");
        }

        $status = PostingStatus::from(substr($event->type, strlen(self::EVENT_PREFIX)));

        if ($status !== PostingStatus::Posted) {
            return $state;
        }

        $stepData = $event->payload['step'] ?? null;

        if (! is_array($stepData)) {
            throw new InvalidArgumentException('Ledger posted event requires a step payload.');
        }

        $step = LedgerStep::fromArray($stepData, 'event.payload.step');
        $transaction = new Transaction(
            $step->id,
            new Entry($step->destination, $step->amount),
            new Entry($step->source, $step->amount),
        );

        return $state->withTransaction($transaction);
    }

    /**
     * @param  list<StatefulCommand>  $commands
     * @return list<StatefulInvariant>
     */
    public static function invariants(): array
    {
        return [
            new StatefulInvariant(
                name: 'balances_zero_sum',
                predicate: static function (mixed $state): bool {
                    if (! $state instanceof LedgerState) {
                        return false;
                    }

                    foreach (Currency::cases() as $currency) {
                        if ($state->currencyTotal($currency) !== 0) {
                            return false;
                        }
                    }

                    return true;
                },
                leanExpression: 's.currencyTotal .usd = 0 ∧ s.currencyTotal .eur = 0',
                leanBaseProof: 'simp [initial, LedgerState.currencyTotal]',
                leanPreservationProof: 'exact eventFor_applyEvent_zero_sum s command h',
            ),
            new StatefulInvariant(
                name: 'transaction_ids_unique',
                predicate: static function (mixed $state): bool {
                    if (! $state instanceof LedgerState) {
                        return false;
                    }

                    $seen = [];

                    foreach ($state->transactions as $transaction) {
                        if (isset($seen[$transaction->id])) {
                            return false;
                        }

                        $seen[$transaction->id] = true;
                    }

                    return true;
                },
                leanExpression: 's.ids.Nodup',
                leanBaseProof: 'simp [initial]',
                leanPreservationProof: 'exact eventFor_applyEvent_ids_nodup s command h',
            ),
            new StatefulInvariant(
                name: 'balanced_journal_matches_balances',
                predicate: static function (mixed $state): bool {
                    if (! $state instanceof LedgerState) {
                        return false;
                    }

                    $expected = [];

                    foreach ($state->transactions as $transaction) {
                        $amount = $transaction->debit->amount;

                        if ($amount->minorUnits <= 0
                            || ! $amount->equals($transaction->credit->amount)) {
                            return false;
                        }

                        $currency = $amount->currency->value;
                        $sourceKey = $currency . ':' . $transaction->credit->account->value;
                        $destinationKey = $currency . ':' . $transaction->debit->account->value;
                        $expected[$sourceKey] = ($expected[$sourceKey] ?? 0) - $amount->minorUnits;
                        $expected[$destinationKey] = ($expected[$destinationKey] ?? 0) + $amount->minorUnits;
                    }

                    ksort($expected);
                    $actual = $state->balances;
                    ksort($actual);

                    return $expected === $actual;
                },
                leanExpression: '∀ (currency : LedgerCurrency) (account : LedgerAccount), s.balances currency account = sumJournal s.transactions currency account',
                leanBaseProof: 'simp [initial, sumJournal]',
                leanPreservationProof: 'exact eventFor_applyEvent_journal s command h',
            ),
        ];
    }


    public static function leanModel(): StatefulLeanModel
    {
        return new StatefulLeanModel(
            namespace: 'Formal.LedgerStateful',
            stateType: 'LedgerState',
            initialExpression: 'initial',
            commandType: 'LedgerCommand',
            outcomeType: 'Unit',
            transitionExpression: '(applyEvent s (eventFor s command))',
            imports: ['Formal.LedgerStateful'],
            opens: ['Formal.LedgerStateful'],
            sourceFiles: ['Formal/LedgerStateful.lean'],
            initialStateExpression: static function (InitialState $initial): string {
                $state = $initial->state;

                if (! $state instanceof LedgerState) {
                    throw new InvalidArgumentException("Initial state {$initial->name} requires a LedgerState.");
                }

                if ($state->transactions === [] && $state->balances === []) {
                    return 'initial';
                }

                throw new InvalidArgumentException(
                    "Initial state {$initial->name} is not the empty ledger state supported by the explicit Lean model adapter.",
                );
            },
        );
    }

    /**
     * @param  list<StatefulCommand>  $commands
     */
    public static function specification(LedgerState $initial, array $commands): StatefulSpecification
    {
        return new StatefulSpecification(
            name: 'ledger',
            initialStates: [new InitialState('initial', $initial)],
            commands: array_values($commands),
            outcomes: ['requested'],
            admissible: static fn(mixed $state, StatefulCommand $command): bool => $state instanceof LedgerState
                && self::admissible($state, $command),
            eventFor: static function (mixed $state, StatefulCommand $command, string $outcome): array {
                if (! $state instanceof LedgerState) {
                    throw new InvalidArgumentException('Ledger stateful specification requires LedgerState.');
                }

                return self::eventFor($state, $command, $outcome);
            },
            applyEvent: static function (mixed $state, StatefulEvent $event): LedgerState {
                if (! $state instanceof LedgerState) {
                    throw new InvalidArgumentException('Ledger stateful specification requires LedgerState.');
                }

                return self::applyEvent($state, $event);
            },
            invariants: self::invariants(),
        );
    }
}
