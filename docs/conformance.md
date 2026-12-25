# PHP conformance against exported scenarios

Besides the refund fixture below, [`examples/orders/`](../examples/orders/)
compares an independent PHP order service with transitions generated from an
explicit stateful specification and includes a terminal-transition mutation.

Pest Formal compares an independent PHP implementation with the scenarios
exported from the Lean refund model. Conformance counts are always reported
separately from Lean theorem verification.

## Pest adapter

```php
use Pest\Formal\Refund\ScenarioFixture;

use function Pest\Formal\conform;

$fixture = ScenarioFixture::fromJson(file_get_contents('scenarios/seed-42.json'));

conform(
    'refund scenarios',
    $fixture,
    $implementation,          // implements Pest\Formal\Conformance\RefundImplementation
    'scenarios/seed-42.json', // used by the replay command
    $replayCommand,           // optional closure building a shell replay command
);
```

`conform()` registers a normal Pest test named `Conformance <name>`. Its output
prints a line such as:

```
Conformance: 8/8 scenarios, 23/23 steps passed, 0 failures (independent PHP conformance; separate from Lean theorem proofs)
```

This line only counts scenario steps; Lean theorem proofs remain separate Pest
tests from `prove()` and are never folded into the conformance total.

## Failure reporting

The runner stops at the first divergence and throws `ConformanceFailed`, whose
message contains:

- the fixture seed,
- the scenario name and step index,
- the request and controlled outcome,
- the expected kind/state from the Lean model,
- the observed kind/state from the PHP implementation,
- a `Replay:` shell command that reproduces the divergence.

`Pest\Formal\Conformance\ScenarioConformanceRunner` can also be used directly
without Pest: it returns a `ConformanceReport` with total/completed scenario
counts, total/passed/checked step counts, failure details and `assertPassed()`.

## Refund fixture and CI

`fixtures/refund` is a standalone Pest 5 project that installs this package
through a Composer path repository. Its independent example implementation
lives in `fixtures/refund/src/RefundService.php` and does not reuse the Lean
model's expected states. Two injected defect variants are included:

- `OffByOneRefundService` accepts a request exceeding the cap by one unit; the
  runner reports the `one-over` scenario step 1 (`declinedExceedsCap` expected,
  `processed` observed).
- `DeclinedAccountingRefundService` incorrectly adds declined refunds to the
  running total; the runner reports the `decline` scenario step 0 (`refunded`
  `0` expected, `300` observed).

Run the fixture with `REFUND_VARIANT=correct|off-by-one|declined-accounting`.
`fixtures/refund/replay.php` is the executable replay command target.

The CI workflow has a dedicated `refund-conformance` job that runs the correct
fixture (must pass) and both defect variants (must fail with the expected
diagnostics and replay output).
