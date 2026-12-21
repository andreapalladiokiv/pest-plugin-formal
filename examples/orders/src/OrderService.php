<?php

declare(strict_types=1);

namespace Example\Orders;

/**
 * Independent native PHP order workflow implementation using enum match
 * transitions. Invalid actions are rejected and leave state unchanged.
 */
class OrderService
{
    public function eventType(OrderWorkflowState $state, OrderAction $action): string
    {
        return match ($state->status) {
            OrderStatus::Pending => match ($action) {
                OrderAction::Reserve => 'order.reserved',
                OrderAction::Cancel => 'order.cancelled',
                OrderAction::Pay, OrderAction::Ship, OrderAction::Deliver => 'order.rejected',
            },
            OrderStatus::Reserved => match ($action) {
                OrderAction::Pay => 'order.paid',
                OrderAction::Cancel => 'order.cancelled',
                OrderAction::Reserve, OrderAction::Ship, OrderAction::Deliver => 'order.rejected',
            },
            OrderStatus::Paid => match ($action) {
                OrderAction::Ship => 'order.shipped',
                OrderAction::Reserve, OrderAction::Pay, OrderAction::Deliver, OrderAction::Cancel => 'order.rejected',
            },
            OrderStatus::Shipped => match ($action) {
                OrderAction::Deliver => 'order.delivered',
                OrderAction::Reserve, OrderAction::Pay, OrderAction::Ship, OrderAction::Cancel => 'order.rejected',
            },
            OrderStatus::Delivered, OrderStatus::Cancelled => 'order.rejected',
        };
    }

    public function apply(OrderWorkflowState $state, OrderAction $action): OrderWorkflowState
    {
        $event = $this->eventType($state, $action);

        return match ($event) {
            'order.reserved' => $state->stock > 0
                ? new OrderWorkflowState(OrderStatus::Reserved, $state->stock - 1, $state->reserved + 1, $state->delivered)
                : new OrderWorkflowState(OrderStatus::Cancelled, $state->stock, 0, $state->delivered),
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
            default => $state,
        };
    }
}
