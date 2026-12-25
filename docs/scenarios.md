# Deterministic replayable scenarios

The order/inventory FSM in [`examples/orders/`](../examples/orders/) has its own
small scenario fixture and conformance runner; the exported Lean refund
scenarios remain documented below.

`lean/Formal/Scenarios.lean` exports replayable refund scenarios by evaluating
the Lean model in `lean/Formal/Refund.lean`. The PHP wrapper
`Pest\Formal\Refund\ScenarioExporter` runs the exporter and returns a parsed
`ScenarioFixture` or the exact JSON text.

```php
use Pest\Formal\Refund\ScenarioExporter;

$exporter = new ScenarioExporter;
$json = $exporter->exportJson(42, 8); // deterministic, newline-terminated JSON
$fixture = $exporter->export(42, 8);
```

From the repository root the exporter can also be run directly:

```bash
lake env lean --run lean/Formal/Scenarios.lean 42 8
```

Reviewed fixtures live under `fixtures/refund/scenarios/`.

## Fixture format (version 1)

The top-level object contains:

- `format`: `"pest-formal-refund-scenarios"`,
- `version`: `1`,
- `seed`: decimal string,
- `bounds`: documented exporter bounds,
- `scenarios`: an ordered array of scenarios.

Each scenario has `name`, `initialState`, and ordered `steps`. Every step has a
zero-based `index`, `request` (`id`, `amount`), controlled `outcome`
(`processed`, `declined` or `missing`), `expectedKind`, and `expectedState`.
A state contains `captured`, `refunded`, `processed` and `declined` (the last
two are lists of requests).

Every model integer field (ids, amounts, totals and the seed) is encoded as a
decimal JSON **string**, e.g. `"captured":"9007199254740993"`. This avoids
floating-point or JSON number precision loss for large integers. Step indices,
the schema version and non-total bounds are small JSON numbers. PHP decoding
uses `Pest\Formal\Refund\IntegerCodec` and rejects values outside the native
signed 64-bit range instead of silently rounding them.

## Covered scenarios

Each exported fixture contains the dedicated scenarios `exact-balance`,
`one-over`, `duplicate-id`, `decline`, `retry-after-missing`,
`invalid-amount` and `large-integers`, followed by `seeded-<seed>` generated
from the seed. The dedicated cases guarantee coverage of the boundary and
outcome rules independent of the seed.

## Bounds

- `seed`: integer `0 .. 9223372036854775807` (`PHP_INT_MAX` / the documented
  `maxSeed` bound).
- `steps`: integer `1 .. 64`; controls the number of steps in `seeded-<seed>`.
- Seeded captured amount: `1000 .. 10000`.
- Seeded request ids: `1 .. 8`.
- Seeded amounts are either `0`, `-3`, the remaining balance, the remaining
  balance plus one, a value in `1..remaining`, or `remaining / 2 + 1`, so they
  stay well within signed 64-bit arithmetic.
- The dedicated `large-integers` scenario uses values above `2^53` (including
  `9007199254740993`) that still fit signed 64-bit PHP integers.

The generator is a fixed 64-bit wrapping linear congruential PRNG, so identical
seeds always produce byte-identical JSON on Lean 4.37.1. Scenarios are bounded
and deterministic; they are not a cryptographic random source.
