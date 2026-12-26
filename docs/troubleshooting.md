# Troubleshooting and diagnostics

Start with the failing command's text output (`Pest` failure or
`vendor/bin/pest-formal` report). It includes the theorem/check name, stable
status, source locations, diagnostics and a `Replay:` command where applicable.
For machine-readable details use `vendor/bin/pest-formal verify --json` or
`--output=report.json`.

## Quick diagnostic commands

```bash
php -v
composer validate --no-check-publish
vendor/bin/pest --version
lake --version
cat lean-toolchain
vendor/bin/pest --colors=never
vendor/bin/pest-formal verify --manifest=checks.json --json
vendor/bin/pest-formal replay --spec=property.php --witness=witness.json --json
```

Check that `lean-toolchain` is exactly `leanprover/lean4:v4.37.1` (or the
pinned version in this repository), that elan is on `PATH`, and that commands
run from the directory containing the Lean project or from the path passed to
`->in(...)`.

## Proof verification symptoms

| Symptom / status | Cause | Fix |
| --- | --- | --- |
| `missing_toolchain` | `lake`/`lean` not on `PATH`, elan toolchain not installed, or no `lean-toolchain` in project | Install elan and the pinned Lean; verify `lake --version`; ensure `lean-toolchain` exists in the project directory and pass the correct `->in()` / `project` path. |
| `declaration_not_found` | Declaration name is not in the built module, wrong module/namespace, or build did not include it | Use the fully qualified Lean name; pass `->module('My.Module')` when the declaration is imported from another module; ensure `lake build <module>` succeeds. |
| `not_a_theorem` | Name refers to a `def`, `axiom`, `opaque`, inductive, constructor, recursor or quotient | Prove a `theorem` declaration; definitions are not proof claims. |
| `invalid_statement` | `expect()`/`expectedProposition` string is not an elaboratable closed Lean term; a typed property references an empty finite enum domain; or a supplied `->satisfiedBy(...)` assignment does not satisfy the assumptions, is missing a variable, has an unknown variable or wrong value type | Check syntax, names, and that the expression is a closed `Prop`; `expect()` is elaborated in the root namespace without the checker's namespaces (`open` directives in a module are not applied), so qualify namespaced names (`MyNamespace.Expr`, `Lean.Expr`), remove placeholders/`sorry`, or fix the manifest/default enum (empty enum domains are rejected rather than vacuously verified). For `satisfiedBy()`, the failure message shows the supplied assignment and reason; fix the example or the assumptions (invalid supplied assignments never fall back to bounded search). |
| `statement_mismatch` | The theorem type is not definitionally equal to the expected proposition | Compare `Expected proposition` and `Proposition` in the output; fix the Lean statement or expectation. `2 + 2 = 4` and `4 = 2 + 2` are definitionally equal, unrelated claims are not. |
| `elaboration_failed` | Lean reported source-located error diagnostics for the checked project (syntax/type/unknown-identifier/duplicate-declaration error, including generated source that did not compile) | Read the `file:line:column` diagnostics; run `lake build <module>` directly; fix the Lean source or imported module. In property proofs a genuine tactic failure is reported as `proof_failed`; generated source that does not compile stays `elaboration_failed` (no counterexample is produced). |
| `process_failure` | The Lean/Lake process was killed, crashed, timed out as a process, hit an I/O/environment error (for example no space left on device), or failed without recognizable Lean source diagnostics for the checked project | Fix the environment/toolchain and rerun; failures are not cached, so a recovered toolchain is recomputed instead of replaying a stale failed proof. |
| `disallowed_axiom` with `sorryAx` | A proof uses `sorry` directly or transitively | Complete the proof; `sorryAx` is always rejected and cannot be allowlisted. |
| `disallowed_axiom` with custom axiom | Proof depends on a user `axiom` not in the policy allowlist | Replace the axiom with a proof, or explicitly opt in via `new AxiomPolicy([...AxiomPolicy::STANDARD_AXIOMS, 'My.axiom'])` / manifest `allowedAxioms` after review. |
| `proof_failed` on a typed property | Lean tactic could not close the generated implication, or the obligation is outside the supported propositional/linear-integer tactic fragment | Check the generated proposition (expected proposition in the failure or use `LeanObligationGenerator`), inspect assumptions, simplify the property, or prove it as a named theorem if outside the supported fragment. |
| `contradictory_assumptions` | Contradiction probe proved the assumptions/precondition unsatisfiable (`assumption → False`), including Boolean/literal contradictions simplified by `try simp_all`; arithmetic-safety preconditions use the same check | The implication/obligations are vacuously true; fix the assumptions so reachable inputs are described, or remove the contradictory condition. |
| `satisfiability_unknown` | Main obligation verified, but the contradiction probe could not decide the assumptions and bounded concrete search found no satisfying assignment rechecked by `DeclaredSemantics` | No counterexample or proof was produced. Supply a concrete satisfying assignment (typed properties: `->satisfiedBy(['x' => 1, ...])`; its values are rechecked by `DeclaredSemantics`, and an invalid supplied assignment fails closed as `invalid_statement` with the assignment and reason instead of searching), simplify the assumptions so the contradiction probe can decide them, or use the opt-in Z3 adapter (`Pest\Formal\Smt\Z3Solver`, setting `FORMAL_Z3_BINARY` if needed) to propose a model. Never treated as `verified`. |
| `timeout` | Build/inspection/verification exceeded the configured timeout | Increase `->timeout()` / manifest `timeout`; warm the cache (`.formal-cache`, `--cache-dir`); check machine load; avoid running concurrent builds outside the plugin locks. |
| `unsupported` with `missing_toolchain` or invalid spec | Required backend/tooling unavailable, or spec file invalid/unsupported | Check toolchain and file paths; for property specs ensure the file returns a `Pest\Formal\Dsl\PropertySpecification`; read the exception message and source span. |

## Property DSL parse errors

`ParseException` diagnostics include `file:line:column` and the unsupported
construct:

- **Ambiguous closure location** — two closures share the same starting line
  or the closure source cannot be found. Put each `assuming()`/`that()` closure
  on its own line(s) and avoid editing the file while a stale cache is used.
- **Unknown/duplicate parameter** — parameter names must match `forAll()`
  declarations exactly; use plain named parameters with no types, defaults,
  references or variadics.
- **Unsupported operator/syntax** — loose comparisons (`==`, `!=`), logical
  `and`/`or`, variable-times-variable multiplication (`$a * $b`),
  division/modulo, negation, casts, strings/floats, function/method calls,
  assignments/mutations, arrays/objects/property access outside mapped
  contract fields are rejected fail-closed. Multiplication by an integer
  literal constant (`$x * 100`, `100 * $x`) is supported consistently in the
  DSL, domain contracts and sampled checks. Rewrite using the supported DSL
  fragment (`+`, `-`, literal `*`, comparisons, `===`, `!==`, `&&`,
  literals/variables, finite-enum exhaustive `match`) or prove a named Lean
  theorem instead.
- **Non-exhaustive enum match / unknown enum case / cross-enum comparison** —
  enumerate every declared case of the same finite PHP enum; missing/duplicate
  cases are rejected.
- **Report says `invalid_specification`** — the manifest/spec did not load or
  the property parser rejected unsupported syntax; the `message` and
  diagnostics contain the exception and source location. The run exits `1` and
  `passed` is `false`; it is never treated as verified.

## Cache and stale-artifact issues

- Cache artifacts live under `.formal-cache/` (or `PEST_FORMAL_CACHE_DIR`).
  Content-addressed keys include declaration/expected proposition, options,
  source/import hashes, toolchain and axiom policy; changing any input misses
  the old key. Set `PEST_FORMAL_DISABLE_CACHE=1` or `--no-cache` to bypass, or
  delete `.formal-cache/` for a cold run.
- A cache entry reused across another declaration/proposition or malformed
  verified payload is rejected, recomputed and overwritten. A changed method
  source changes the Lean/property input hash; stale artifacts are not trusted.
- Cache corruption/truncation/orphan temp files are ignored safely. If the
  directory is not writable, verification continues without caching.
- Cache checksums are integrity checks for corruption, not protection against a
  malicious local writer; use filesystem permissions/CI isolation.

## Counterexample and witness issues

| Status | Meaning | Fix |
| --- | --- | --- |
| `stale_witness` | Property name/fingerprint or semantics version no longer matches the witness | Regenerate the witness from the current property; do not edit property assumptions/conclusion/bindings while reusing old witnesses. |
| `invalid_witness` | Malformed JSON/schema, missing/unknown/duplicate assignments, wrong type, non-canonical integer, unsupported semantics | Use the versioned witness format (integers as canonical decimal strings); reload with `Witness::fromJson($json, $property)`. |
| `model_failure` | Fresh witness does not satisfy assumptions and violate conclusion under declared semantics | The witness does not refute this property; find the first failing step or regenerate with the current property/bounds. |
| `php_divergence` | Declared semantics violation confirmed but PHP predicate accepts the input | PHP diverges from the declared model; fix PHP or the model/adapter and keep assumptions explicit. |
| `php_failure` | PHP predicate threw or returned non-bool while model violation stands | Inspect the reported PHP error (for example overflow promotion/`TypeError`); ensure predicate has strict parameter/return types matching the bindings. |
| `refuted` | Fresh witness satisfies assumptions and violates conclusion (and PHP predicate agrees when supplied) | This is a successful refutation: the property is false on the witness; fix the implementation or property. |

Counterexample CLI exit codes: `0` refuted, `1` stale/invalid/model-failure/
divergence/PHP-failure, `2` usage/file errors. `--no-minimize` skips
minimization; `--output` writes the minimized witness.

## Conformance failures

A conformance failure prints `Seed`, `Scenario`, `Step`, `Expected` and
`Observed` state/kind plus a `Replay:` command. Run the replay command to
reproduce the first divergence. Checks to make:

- The implementation must implement `Pest\Formal\Conformance\RefundImplementation`
  and return `RefundExecution` with the expected `StepKind` and full `RefundState`;
- The scenario fixture must use format `pest-formal-refund-scenarios` v1 with
  canonical decimal integer strings in state/request fields and step indexes
  matching positions;
- Conformance counts are separate from Lean theorem proofs; a passing
  conformance run is sampled evidence, not a universal proof;
- If a fixture step has zero scenarios/steps, the report is not successful
  (empty selection fails closed).

## Reports and CLI exit codes

`vendor/bin/pest-formal verify` exits `0` when all **required** checks pass
(optional failures are reported and still exit `0`), `1` when a required check
fails (including `invalid_specification`, `missing_toolchain`, `timeout`,
`statement_mismatch`, `disallowed_axiom`, `proof_failed`), `2` for usage/config
errors (missing/invalid arguments, malformed manifest/report path, unreadable
files), and `3` when the manifest has zero checks or `--filter` matches none.
With `--json`, usage errors emit a versioned report with `status: error` and
exit `2`. Report schema/version mismatches are rejected by
`VerificationReport::fromJson()`/`CheckManifest` instead of guessed. Relative
paths in manifests resolve from the manifest directory.

## Getting help

Collect: PHP/Composer/Pest/Lean versions (`php -v`, `composer --version`,
`vendor/bin/pest --version`, `lake --version`), `lean-toolchain`, the failing
command and full output/JSON report, minimal Lean/property/witness/scenario
files, and the replay command for counterexamples/conformance. See
[manual.md](manual.md), [support-policy.md](support-policy.md),
[proof-audit.md](proof-audit.md) and the topic docs under `docs/`.
