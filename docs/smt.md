# Optional SMT counterexample search

`Pest\Formal\Smt\Z3Solver` is an optional adapter for the pinned Z3 4.13.4
release. It is not required by Composer, and its absence never affects Lean
proof verification.

```php
use Pest\Formal\Smt\Z3Solver;

$result = (new Z3Solver)->search($property, timeoutSeconds: 5.0);

if ($result->hasCounterexample()) {
    // Only SAT models that replay against DeclaredSemantics are accepted.
    $assignments = $result->assignments;
}
```

Result statuses are `sat`, `unsat`, `contradictory`, `unknown`, `timeout`,
`unavailable`, `model_failure` and `invalid_specification`. `unsat` is search
evidence and never a proof; only the Lean verifier can report `proven`.
Timeouts, unavailable solvers and rejected candidates never produce a proof or
a refutation.

`Pest\Formal\Replay\PhpReplay` rechecks a candidate against the declared
unbounded-integer semantics first, then optionally executes a PHP predicate and
classifies `model_violation`, `php_divergence`, `php_failure` or
`model_failure` separately.

The Z3 binary is resolved only from the constructor `binary:` argument, the
`FORMAL_Z3_BINARY` environment variable, or `z3` on `PATH`, in that order
(`new Z3Solver(binary: '/path/to/z3')` or
`FORMAL_Z3_BINARY=/path/to/z3`). There is no built-in machine-specific path;
when nothing resolves, the solver reports `unavailable`.

Relative binary paths are canonicalized with `realpath()` when resolved, so
`version()` and `search()` use the same absolute executable even though search
runs Z3 from a temporary directory.

Install and benchmark commands, pinned solver version, mismatch notes and the
ship recommendation are in
[ADR 0002](adr/0002-z3-counterexample-backend.md). Run the reviewed benchmark
with `php fixtures/smt/benchmark.php`.
