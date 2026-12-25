# Order and inventory FSM example

A standalone Pest 5 project modelling an order/inventory finite state machine
with PHP enums, exhaustive `match` transitions, Lean proofs, scenario
conformance against an independent PHP service, and a bounded stateful
property.

## Requirements and commands

PHP 8.4, Composer 2 and Lean 4.37.1 via elan (pinned `lean-toolchain` is
`v4.37.1`). From `examples/orders/`:

```bash
composer install --no-interaction --prefer-dist
vendor/bin/pest
vendor/bin/pest --filter='Lean proof'
vendor/bin/pest --parallel
php replay-orders.php --fixture=scenarios/order-lifecycle.json --variant=correct
php replay-orders.php --fixture=scenarios/order-lifecycle.json --variant=terminal-mutation
```

The correct scenario replay exits `0` with `No divergence`. The
`terminal-mutation` variant uses `TerminalAllowingOrderService`, which allows
`pay` from the terminal `delivered` state and moves the order back to `paid`;
it exits `1` with `Divergence reproduced` and the first mismatching
scenario/step/state.

## What is exercised

- **Exhaustive enum match proofs:** `OrderStatus` cases are quantified with
  `finiteEnum()`; the Lean obligation checks every case of an allowed-transition
  `match` enumeration and proves that no allowed transition leaves a terminal
  state (`delivered` or `cancelled`). A stale match missing `Cancelled` is
  rejected by the parser with an exhaustiveness diagnostic and source span.
- **Invalid terminal transition mutation:** a variant property that permits
  `delivered -> paid` is verified directly with `PropertyVerifier` and must
  fail, proving that Lean rejects the terminal mutation rather than silently
  accepting it. `TerminalAllowingOrderService` is the matching PHP mutation
  caught by scenario conformance and the stateful explorer.
- **Scenario conformance against PHP:** `scenarios/order-lifecycle.json`
  contains happy-path, cancellation/re-reservation, rejected pending actions
  and rejected terminal actions; a direct check also keeps an out-of-stock
  reservation rejected consistently in both implementations.
  `OrderScenarioRunner` compares the independent `OrderService` implementation
  against transitions generated from `OrderMachine::specification()` and
  reports scenario/step counts and replay commands separately from proofs.
- **Stateful property and proofs:** `OrderMachine` defines commands for all
  five `OrderAction` cases, explicit `order.rejected` events for invalid
  actions and invariants for inventory unit conservation, terminal delivery
  status and reservation/status agreement. `StatefulExplorer` performs bounded
  exploration (explicitly not a proof) and rejects a mutation that allows
  paying a delivered order; generated scenarios are replayed against
  `OrderService`. The explicit Lean model in
  `lean/Formal/Orders.lean` mirrors the status/action transition rules,
  reservation/delivery/cancellation updates and rejected no-op events;
  `StatefulObligationVerifier` proves the base and preservation obligations of
  all three invariants (6/6 verified) over actual `OrderState` transitions,
  replacing the earlier unrelated arithmetic-only property.
