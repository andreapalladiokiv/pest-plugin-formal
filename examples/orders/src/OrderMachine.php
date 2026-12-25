<?php

declare(strict_types=1);

namespace Example\Orders;

use InvalidArgumentException;
use Pest\Formal\Stateful\InitialState;
use Pest\Formal\Stateful\StatefulCommand;
use Pest\Formal\Stateful\StatefulEvent;
use Pest\Formal\Stateful\StatefulInvariant;
use Pest\Formal\Stateful\StatefulLeanModel;
use Pest\Formal\Stateful\StatefulSpecification;

/**
 * Stateful specification of the order/inventory transition system. Commands
 * are all five actions; invalid transitions produce explicit `order.rejected`
 * events so exploration can observe and reason about terminal states.
 */
final class OrderMachine
{
    public const string COMMAND_PREFIX = 'order.';

    public const string EVENT_PREFIX = 'order.';

    public static function command(OrderAction $action): StatefulCommand
    {
        return new StatefulCommand(self::COMMAND_PREFIX.$action->value);
    }

    public static function actionFromCommand(StatefulCommand $command): OrderAction
    {
        if (! str_starts_with($command->name, self::COMMAND_PREFIX)) {
            throw new InvalidArgumentException("Unknown order command: {$command->name}");
        }

        $suffix = substr($command->name, strlen(self::COMMAND_PREFIX));

        return OrderAction::tryFrom($suffix)
            ?? throw new InvalidArgumentException("Unknown order action: {$suffix}");
    }

    public static function admissible(OrderWorkflowState $state, StatefulCommand $command): bool
    {
        try {
            self::actionFromCommand($command);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * @return list<StatefulEvent>
     */
    public static function eventFor(OrderWorkflowState $state, StatefulCommand $command, string $outcome): array
    {
        $action = self::actionFromCommand($command);
        $event = match ($state->status) {
            OrderStatus::Pending => match ($action) {
                OrderAction::Reserve => $state->stock > 0 ? 'order.reserved' : 'order.rejected',
                OrderAction::Cancel => 'order.cancelled',
                default => 'order.rejected',
            },
            OrderStatus::Reserved => match ($action) {
                OrderAction::Pay => 'order.paid',
                OrderAction::Cancel => 'order.cancelled',
                default => 'order.rejected',
            },
            OrderStatus::Paid => match ($action) {
                OrderAction::Ship => 'order.shipped',
                default => 'order.rejected',
            },
            OrderStatus::Shipped => match ($action) {
                OrderAction::Deliver => 'order.delivered',
                default => 'order.rejected',
            },
            OrderStatus::Delivered, OrderStatus::Cancelled => 'order.rejected',
        };

        return [new StatefulEvent($event, ['action' => $action->value])];
    }

    public static function applyEvent(OrderWorkflowState $state, StatefulEvent $event): OrderWorkflowState
    {
        return match ($event->type) {
            'order.reserved' => new OrderWorkflowState(OrderStatus::Reserved, $state->stock - 1, $state->reserved + 1, $state->delivered),
            'order.paid' => new OrderWorkflowState(OrderStatus::Paid, $state->stock, $state->reserved, $state->delivered),
            'order.shipped' => new OrderWorkflowState(OrderStatus::Shipped, $state->stock, $state->reserved, $state->delivered),
            'order.delivered' => new OrderWorkflowState(
                OrderStatus::Delivered,
                $state->stock,
                $state->reserved - 1,
                $state->delivered + 1,
            ),
            'order.cancelled' => $state->status === OrderStatus::Reserved
                ? new OrderWorkflowState(OrderStatus::Cancelled, $state->stock + $state->reserved, 0, $state->delivered)
                : new OrderWorkflowState(OrderStatus::Cancelled, $state->stock, 0, $state->delivered),
            'order.rejected' => $state,
            default => throw new InvalidArgumentException("Unknown order event type: {$event->type}"),
        };
    }

    /**
     * @return list<StatefulInvariant>
     */
    public static function invariants(int $initialStock = 5): array
    {
        return [
            new StatefulInvariant(
                name: 'inventory_units_conserved',
                predicate: static fn (mixed $state): bool => $state instanceof OrderWorkflowState
                    && $state->totalUnits() === $initialStock,
                leanExpression: "s.stock + s.reserved + s.delivered = {$initialStock}",
                leanBaseProof: 'simp',
                leanPreservationProof: "rw [applyEvent_total]\nexact h",
            ),
            new StatefulInvariant(
                name: 'delivered_is_terminal_status',
                predicate: static fn (mixed $state): bool => $state instanceof OrderWorkflowState
                    && ($state->delivered === 0 || $state->status === OrderStatus::Delivered),
                leanExpression: 's.delivered = 0 ∨ s.status = OrderStatus.delivered',
                leanBaseProof: 'simp',
                leanPreservationProof: 'exact eventFor_applyEvent_delivered_terminal s command h',
            ),
            new StatefulInvariant(
                name: 'reservation_matches_status',
                predicate: static fn (mixed $state): bool => $state instanceof OrderWorkflowState
                    && match ($state->status) {
                        OrderStatus::Reserved, OrderStatus::Paid, OrderStatus::Shipped => $state->reserved === 1,
                        OrderStatus::Pending, OrderStatus::Delivered, OrderStatus::Cancelled => $state->reserved === 0,
                    },
                leanExpression: '((s.status = OrderStatus.reserved ∨ s.status = OrderStatus.paid ∨ s.status = OrderStatus.shipped) → s.reserved = 1) ∧ ((s.status = OrderStatus.pending ∨ s.status = OrderStatus.delivered ∨ s.status = OrderStatus.cancelled) → s.reserved = 0)',
                leanBaseProof: 'simp',
                leanPreservationProof: 'exact eventFor_applyEvent_reservation_matches s command h',
            ),
        ];
    }

    public static function leanModel(int $initialStock = 5): StatefulLeanModel
    {
        return new StatefulLeanModel(
            namespace: 'Formal.Orders',
            stateType: 'OrderState',
            initialExpression: "initial ({$initialStock} : Int)",
            commandType: 'OrderAction',
            outcomeType: 'Unit',
            transitionExpression: '(applyEvent s (eventFor s command))',
            imports: ['Formal.Orders'],
            opens: ['Formal.Orders'],
            sourceFiles: ['Formal/Orders.lean'],
            initialStateExpression: static function (InitialState $initial): string {
                $state = $initial->state;

                if (! $state instanceof OrderWorkflowState) {
                    throw new InvalidArgumentException("Initial state {$initial->name} requires an OrderWorkflowState.");
                }

                $status = match ($state->status) {
                    OrderStatus::Pending => 'OrderStatus.pending',
                    OrderStatus::Reserved => 'OrderStatus.reserved',
                    OrderStatus::Paid => 'OrderStatus.paid',
                    OrderStatus::Shipped => 'OrderStatus.shipped',
                    OrderStatus::Delivered => 'OrderStatus.delivered',
                    OrderStatus::Cancelled => 'OrderStatus.cancelled',
                };

                return sprintf(
                    '({ status := %s, stock := (%d : Int), reserved := (%d : Int), delivered := (%d : Int) } : OrderState)',
                    $status,
                    $state->stock,
                    $state->reserved,
                    $state->delivered,
                );
            },
        );
    }

    /**
     * @param  list<StatefulCommand>|null  $commands
     */
    public static function specification(OrderWorkflowState $initial, ?array $commands = null): StatefulSpecification
    {
        $commands ??= array_map(static fn (OrderAction $action): StatefulCommand => self::command($action), OrderAction::cases());

        return new StatefulSpecification(
            name: 'orders',
            initialStates: [new InitialState('initial', $initial)],
            commands: array_values($commands),
            outcomes: ['accepted'],
            admissible: static fn (mixed $state, StatefulCommand $command): bool => $state instanceof OrderWorkflowState
                && self::admissible($state, $command),
            eventFor: static function (mixed $state, StatefulCommand $command, string $outcome): array {
                if (! $state instanceof OrderWorkflowState) {
                    throw new InvalidArgumentException('Order stateful specification requires OrderWorkflowState.');
                }

                return self::eventFor($state, $command, $outcome);
            },
            applyEvent: static function (mixed $state, StatefulEvent $event): OrderWorkflowState {
                if (! $state instanceof OrderWorkflowState) {
                    throw new InvalidArgumentException('Order stateful specification requires OrderWorkflowState.');
                }

                return self::applyEvent($state, $event);
            },
            invariants: self::invariants($initial->totalUnits()),
        );
    }
}
