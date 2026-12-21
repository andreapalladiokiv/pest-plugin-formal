# Bounded counterexample search

`Pest\Formal\Counterexample\BoundedCounterexampleSearch` deterministically
searches a finite assignment domain for a witness that satisfies the
assumptions and violates the conclusion in the declared unbounded-integer
semantics.

```php
use Pest\Formal\Counterexample\BoundedCounterexampleSearch;
use Pest\Formal\Counterexample\SearchLimits;

$result = (new BoundedCounterexampleSearch)->search(
    $property,
    new SearchLimits(
        integerMin: 0,
        integerMax: 2,
        maxAssignments: 1000,
    ),
);

if ($result->isRefuted()) {
    $json = $result->witness()?->toJson();
}
```

## Deterministic ordering and limits

- Variables are enumerated in property binding order; integers ascend from
  `integerMin` to `integerMax`, Booleans go `false` then `true`.
- `maxAssignments` bounds complete evaluated assignments; `timeoutSeconds` is
  optional.
- Identical property, limits and semantics produce identical witnesses,
  metadata and JSON.

For the refund property without its upper bound (`0 <= refunded <= captured &&
0 < amount ⇒ refunded + amount <= captured`) with limits `0..2` and budget
`1000`, the deterministic off-by-one witness is
`captured=0, refunded=0, amount=1`, found after two assignments.

## Outcomes are never proofs

`SearchResult` wraps a `VerificationOutcome` and statistics (`examined`,
`boundsExhausted`, `budgetExhausted`, `stopReason`). Its constructor rejects a
`proven` outcome.

- A found witness yields `refuted` with a versioned, replayable `Witness`
  whose reproducibility metadata records the generator, target platform and
  limits.
- Exhausting all finite bounds yields `unknown` (`boundsExhausted=true`): a
  finite check is not a universal proof.
- Exhausting `maxAssignments` yields `unknown` (`budgetExhausted=true`).
- A search timeout yields `timeout`.
- Invalid property types yield `invalid_specification`.

## Optional Z3 adapter

ADR 0002 approved shipping an opt-in Z3 adapter. `Z3CounterexampleSearch`
wraps `Z3Solver` into the same `SearchResult`/`Witness` model:

- `sat` candidate that replays as a model violation → `refuted`;
- `unsat` → `unknown` (search evidence only, never a proof);
- contradictory assumptions → `invalid_specification`;
- solver timeout → `timeout`;
- unavailable solver or mismatched version → `unsupported`;
- model replay failure → `unknown` with `stopReason=model_failure`.

No unavailable solver, timeout or exhausted bound can yield `proven`, and the
adapter is never constructed automatically.

The standalone [`examples/checkout/`](../examples/checkout/) project searches for
a rounding-splitter witness, replays it with a PHP predicate and minimizes it.

Replay, minimization, the Pest helper and CLI commands are documented in
[replay.md](replay.md).
