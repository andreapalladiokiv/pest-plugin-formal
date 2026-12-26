# ADR 0002: Optional Z3 counterexample search with PHP replay

- Status: Accepted
- Date: 2026-12-21
- Issue: #12
- Decision: **Ship an opt-in Z3 adapter** for counterexample search, never as
  a proof source and never as a Composer or runtime requirement.

## Context

Lean obligations are checked in #7. When an obligation fails, a failed tactic
does not say whether the property is false or merely too hard. We evaluated
whether an optional SMT solver can propose concrete assignments and whether
those candidates survive independent replay against the declared unbounded
integer semantics and real PHP code.

## Pinned solver

Benchmarks and tests use **Z3 4.13.4 (64-bit, Linux x86-64 glibc 2.35)** from
`https://github.com/Z3Prover/z3/releases/download/z3-4.13.4/z3-4.13.4-x64-glibc-2.35.zip`.
Install Z3 outside the repository, for example under `$HOME/.local`:

```bash
Z3_DIR="$HOME/.local/z3-4.13.4"
mkdir -p "$Z3_DIR" && cd "$Z3_DIR"
curl -sSfLO https://github.com/Z3Prover/z3/releases/download/z3-4.13.4/z3-4.13.4-x64-glibc-2.35.zip
unzip z3-4.13.4-x64-glibc-2.35.zip
mkdir -p bin && ln -s ../z3-4.13.4-x64-glibc-2.35/bin/z3 bin/z3
bin/z3 --version   # Z3 version 4.13.4 - 64 bit
```

`Z3Solver` resolves the binary only from the constructor `binary:` argument,
the `FORMAL_Z3_BINARY` environment variable, or `z3` on `PATH`, in that order
(for example, `export FORMAL_Z3_BINARY="$Z3_DIR/bin/z3"` or add
`"$Z3_DIR/bin/z3"` to `PATH`). There is no built-in development-machine path.
`Z3Solver` rejects a different version as `unavailable`; absence of Z3 leaves
every Lean proof and test usable. The main CI job installs pinned Z3 and sets
`FORMAL_Z3_BINARY` to exercise the optional benchmark/adapter tests; no CI job
requires Z3 to run the Lean suite.

## Benchmark harness

`fixtures/smt/benchmark.php` runs four reviewed examples and emits JSON:

```bash
php fixtures/smt/benchmark.php
```

Observed on the pinned solver (post-processing timings vary by machine):

| Example | Solver status | Evidence |
| --- | --- | --- |
| true property (`0 <= x <= 10 ⇒ x <= 10`) | `unsat` | search evidence only, `isProof=false` |
| false property (`0 <= x <= 3 ⇒ x < 3`) | `sat` | unique model `x=3`; declared replay `assumption=true conclusion=false`; PHP replay `model_violation` |
| contradictory assumptions (`x < 0 && 0 <= x`) | `contradictory` | distinguished from a true property and never a proof |
| timed-out query (timeout 1 ms) | `timeout` | bounded, no counterexample, never a proof |

## Replay and mismatch handling

The adapter has explicit outcomes: `sat`, `unsat`, `contradictory`, `unknown`,
`timeout`, `unavailable`, `model_failure` and `invalid_specification`.

1. The property DSL is encoded as quantifier-free SMT-LIB2 with hygiene-safe
   symbols (for example `v0_x`) and unbounded `Int`/`Bool` sorts.
2. The assumptions are checked separately from `assumptions ∧ ¬conclusion`, so
   contradictory assumptions are not confused with a true property.
3. A `sat` model is parsed without floating point, requiring native 64-bit PHP
   integers for replay, and is replayed by `DeclaredSemantics` (arbitrary
   precision decimal integers). If the candidate does not satisfy the
   assumptions and violate the conclusion, the result is `model_failure`, not
   a refutation.
4. When PHP replay is requested, the PHP predicate is executed separately and
   classified:
   - `model_violation`: declared semantics and PHP both reject the assignment;
   - `php_divergence`: declared semantics rejects the model violation but PHP
     accepts it;
   - `php_failure`: PHP throws or returns a non-Boolean value, for example
     arithmetic overflow promotion followed by `TypeError` as observed in
     ADR 0001;
   - `model_failure`: the candidate was stale, incomplete, mistyped or did not
     violate the declared property.
5. `unsat` from Z3 is deliberately reported as search evidence, **not** as
   `proven`. Only the existing Lean theorem verifier, axiom policy and proof
   checks can establish a universal proof. Timeouts, unknown results and
   unavailable solvers never yield a proof or a counterexample.

## Known mismatches and limitations

- Z3 reasons over linear integer arithmetic; it cannot validate PHP runtime
  behavior such as overflow-to-float promotion or exception paths. That is why
  PHP replay is classified separately from declared-semantics replay.
- Z3 models outside the native 64-bit range cannot be replayed by the current
  PHP witness format and are rejected as model failures rather than rounded.
- Z3 version changes can alter models and timings, so the adapter requires the
  pinned version, and reviewed benchmark fixtures record the version.
- A solver timeout or resource limit returns `timeout`; it is not evidence that
  no counterexample exists.

## Recommendation

Ship the adapter as an **opt-in** diagnostic backend (`Pest\Formal\Smt\Z3Solver`)
with explicit invocation. Keep Lean verification independent and primary,
document its optional installation, and require independent replay before any
`refuted` outcome is reported. Do not add Z3 to Composer requirements or make
its absence fail Lean proofs or the default test suite.
