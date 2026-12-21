# Replaying and minimizing counterexamples

See the standalone [`examples/checkout/`](../examples/checkout/) project for a
bounded search, PHP predicate replay and minimized witness with a reproducible
CLI command.

For replayable stateful PHP histories, snapshot comparison, dependency-aware
shrinking and the standalone refund example, see [stateful.md](stateful.md).

Counterexamples are useful only when they can be independently rechecked and
reproduced. `Pest\Formal\Counterexample\CounterexampleReplay` performs that
flow before any refutation is reported:

1. **Freshness and completeness**: `Witness::assertMatches($property)` rejects
   stale property identities/semantics and missing or unknown assignments.
2. **Independent recheck**: `DeclaredSemantics` evaluates the assumptions and
   conclusion itself (arbitrary-precision decimal integers, never PHP
   floating point). A candidate that fails this check is `model_failure` and
   never a refutation.
3. **Optional PHP replay**: a PHP predicate executed on the assignment is
   classified separately from the model violation (`php_divergence`,
   `php_failure` or agreement).
4. **Minimization**: `WitnessMinimizer` tries simpler values (smaller absolute
   magnitude, Booleans `true -> false`) and accepts a candidate only while the
   declared violation is preserved, within an explicit `MinimizationBudget`
   (`maxAttempts`, default 200). Each accepted integer has strictly smaller
   absolute value, so descent terminates; when the budget runs out the last
   valid witness is returned with `budgetExhausted=true`.
5. **Replay command**: every result prints a shell command that reproduces the
   report. Enum witness values are printed with their class and case
   (`App\Mode::Live`) in text and JSON minimization summaries instead of a
   backing scalar.

## Result statuses

- `refuted`: model violation independently confirmed; PHP predicate (if any)
  also reports the property violated.
- `php_divergence`: model violation confirmed, but the PHP predicate accepts
  the assignment (PHP differs from the declared semantics).
- `php_failure`: model violation confirmed, but PHP threw an exception or
  returned a non-Boolean value (for example overflow promotion followed by
  `TypeError`).
- `model_failure`: fresh witness did not satisfy the assumptions and violate
  the conclusion.
- `stale_witness`: property fingerprint/name or semantics version does not
  match.
- `invalid_witness`: witness shape, types or assignments are incomplete or
  malformed.

## API

```php
use Pest\Formal\Counterexample\CounterexampleReplay;
use Pest\Formal\Counterexample\MinimizationBudget;

$result = (new CounterexampleReplay)->replay(
    $property,
    $witness,
    $phpPredicate,            // optional Closure receiving bindings in order
    new MinimizationBudget(200),
    'vendor/bin/pest-formal replay --spec=... --witness=...',
);

if ($result->isRefuted()) {
    $minimized = $result->minimizedWitness; // fresh, still violates
}
```

`WitnessMinimizer` is also usable directly and throws `InvalidWitnessException`
if the input witness is stale or does not violate the property.

## Pest helper

```php
use function Pest\Formal\counterexample;

counterexample(
    'refund off-by-one witness',
    $property,
    $witness,
    $phpPredicate,
    new MinimizationBudget(200),
    $replayCommand,
);
```

This registers a normal Pest test named `Counterexample <name>`. It prints the
report and passes only when a fresh witness replays as `refuted`; stale input,
PHP divergence/failure or model failure fails the test with the report.

## CLI

`bin/pest-formal` is installed through Composer as `vendor/bin/pest-formal`.
It supports `replay` and `minimize` (alias) with the same options:

```bash
vendor/bin/pest-formal replay \
  --spec=fixtures/counterexample/property.php \
  --witness=fixtures/counterexample/witness.json \
  --php=fixtures/counterexample/predicate.php \
  --budget=200
```

Options:

- `--spec=<file.php>`: file returning a `PropertySpecification`.
- `--witness=<witness.json>`: versioned witness JSON file.
- `--php=<predicate.php>`: optional file returning a `Closure` predicate.
- `--budget=<attempts>`: minimization attempt budget (positive integer).
- `--no-minimize`: recheck and classify without minimization.
- `--output=<file>`: write the minimized witness JSON and use it in the
  printed replay command.
- `--json`: print the portable result object instead of text.

Exit codes (shared with the versioned report CLI; see
[reports.md](reports.md)): `0` when the witness is confirmed `refuted`; `1` for
stale, invalid, model-failure, divergence or PHP-failure reports; `2` for usage
or file errors; `3` is reserved for an empty verification selection.

The old witness in `fixtures/counterexample/witness.json`
(`captured=2, refunded=0, amount=3`) minimizes to the known off-by-one case
`captured=0, refunded=0, amount=1` in four attempts; executing the printed
`Replay:` command reproduces the `refuted` report.
