<?php

declare(strict_types=1);

namespace Example\Orders;

/**
 * Deliberate terminal-state mutation: `pay` from a delivered order moves it
 * back to paid instead of rejecting the invalid terminal transition.
 */
final class TerminalAllowingOrderService extends OrderService
{
    public function eventType(OrderWorkflowState $state, OrderAction $action): string
    {
        if ($state->status === OrderStatus::Delivered && $action === OrderAction::Pay) {
            return 'order.paid';
        }

        return parent::eventType($state, $action);
    }

    public function apply(OrderWorkflowState $state, OrderAction $action): OrderWorkflowState
    {
        if ($state->status === OrderStatus::Delivered && $action === OrderAction::Pay) {
            return new OrderWorkflowState(OrderStatus::Paid, $state->stock, $state->reserved, $state->delivered);
        }

        return parent::apply($state, $action);
    }
}
