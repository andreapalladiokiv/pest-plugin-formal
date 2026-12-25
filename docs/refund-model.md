# Refund outcome model

`lean/Formal/Refund.lean` contains a self-contained executable Lean model of
refunds. It is imported by `Formal` and built with `lake build Formal`.

## State and controlled outcomes

A `RefundState` records:

- `captured : Int` — the captured amount,
- `refunded : Int` — the live running total of processed refunds,
- `processed : List RefundRequest` — refunds actually processed,
- `declined : List RefundRequest` — refunds declined by the gateway.

Each request has an integer `id` and `amount`. The controlled outcome supplied
to `submit` is one of `processed`, `declined`, or `missing`.

Validation runs before the outcome is applied, in this order:

1. a duplicate `id` already in `processed` is declined as `declinedDuplicate`
   and leaves state unchanged, even if the outcome says `processed`;
2. an `amount <= 0` is declined as `declinedInvalidAmount` and changes nothing;
3. `refunded + amount > captured` is declined as `declinedExceedsCap` and
   changes nothing;
4. otherwise:
   - `missing` records `missingOutcome` and changes nothing, so the same id can
     be retried later;
   - `declined` records `declinedByGateway` and appends the request to
     `declined`, without touching `refunded` or `processed`;
   - `processed` records `processed`, adds the amount to `refunded`, and appends
     the request to `processed`.

All amounts and ids are unbounded mathematical integers (`Int`).

## Proven invariants

The Lean library proves, over the `Reachable` states generated from any initial
captured amount `captured >= 0`:

- `Formal.Refund.reachable_cap` — `0 <= refunded` and `refunded <= captured`
  (the cap invariant);
- `Formal.Refund.reachable_running_total_eq_sum` — the live running total
  `refunded` equals `sumProcessed processed`;
- `Formal.Refund.replay_agrees_with_live_accounting` — replaying a history
  from the initial state equals the live history, and replay's running total
  equals the sum of its processed refunds;
- `Formal.Refund.full_refund_reachable` — a full refund of 100 out of 100 is
  reachable and processed;
- `Formal.Refund.declined_refund_reachable` — a gateway decline is reachable,
  records the declined request and keeps `refunded = 0`.

It also proves transition lemmas specifying duplicate ids, invalid amounts,
over-cap declines, missing outcomes and declines.

`lean/Formal/Stateful.lean` adds explicit command events (`RefundEvent`,
`eventFor`, `applyEvent`) and proves that event application equals `submit`.
`lean/Formal/Replay.lean` proves snapshot restoration plus suffix replay agrees
with full replay for every split, relates an optimized journal to full replay,
and checks the mixed duplicate/decline/missing stream. The PHP stateful
helpers, valid-stream assumptions and history example are documented in
[stateful.md](stateful.md).
