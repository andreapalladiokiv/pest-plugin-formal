# Public API stability for 1.0.0

The 1.0 release freezes the surface below. Stable items follow
semantic versioning: backward-compatible additions are allowed in 1.x, while
removals or incompatible changes require a 2.0. Experimental items are opt-in,
may change or disappear, and must not be required for a passing CI run.
Deferred items are explicitly not part of 1.0.

`@api` docblocks mark stable public entry points; `@internal` marks cache and
temporary-directory support classes that are not part of the supported surface.
The `Pest\Formal\*` namespace remains the package namespace; classes not listed
as stable are implementation details unless documented as experimental. The
canonical source repository is
[`andreapalladiokiv/pest-plugin-formal`](https://github.com/andreapalladiokiv/pest-plugin-formal)
(`main` branch), while the Composer package/vendor remains
`sanchous98/pest-plugin-formal` by explicit decision.

## Classification

| Area | Classification | Surface and reasons |
| --- | --- | --- |
| Pest DSL | **Stable** | `prove()`, `integer()`, `boolean()`, `finiteEnum()`, `forAll`/`assuming`/`that`, `satisfiedBy()` (optional concrete assignment candidate rechecked by `DeclaredSemantics`, never trusted blindly and not part of the property fingerprint; invalid or non-satisfying supplied assignments fail closed as `invalid_statement` without fallback search), `PendingProof`, `ProofDefinition`, `ProofVerificationFailed`, `Pest\Formal\Dsl\*` (including `PropertySpecification::satisfiedBy()`), `Pest\Formal\Expression\*`. Working README quickstart, property fixture and contract fixtures depend on this surface; syntax rejection is fail-closed. |
| Contracts and domain validation | **Stable** | `contract()`, `checkContract()`, `domainContract()`, `Requires`/`Ensures` attributes, `Pest\Formal\Contract\*` (`PendingContractCheck`, `ContractCheckDefinition`, `ContractChecker`, `ContractCheckResult`, `ContractCheckRefused`, `ContractInputGenerator`, `MethodContractDiscovery`, `MethodContract`, `Ensures`, `Requires`), `Pest\Formal\Domain\*`, `Pest\Formal\Report\ContractEvidence*`, `ContractReport`, `ContractEvidenceReporter` (including `modelProof()`; `propertyProof()` is `@internal`, used only by self-verification reporting-policy conformance), `ContractCheckFailed`. Evidence kinds stay distinct and never upgrade sampled checks to proofs. Contracts support `int`, `bool`, unit/backed enum parameters/results and explicitly mapped immutable value objects with nested value objects/enum fields. `ValueObjectMapping` adds stable `accessor` field arguments and `factory(string|Closure)` construction; `ContractChecker`, `MethodContractDiscovery`, `ContractInputGenerator`, `ContractEvidenceReporter` and `ContractCheckDefinition` accept an optional `ValueObjectMappingRegistry` (and `checkContract()`/`ContractCheckDefinition`/`PendingContractCheck` expose `mapping()`/`mappings()` or named `mappings:`). `checkContract()` builds mapped objects through the constructor/factory, discards and counts constructor/factory refusals, checks mapped parameter/result fields, and shrinks failures field by field recursively. Multiplication by an integer literal constant is accepted consistently across parser, semantics, domain validation and sampled checks (Lean `omega` translation only for that literal fragment); non-literal multiplication is rejected fail-closed. Mapped value-object conditions and extra calls have no Lean translation, so `modelProof()` fails closed as `unsupported`. `Ensures` names the returned value by calling the method itself with its own parameters in order using PHP notation (`$this->sub($a, $b)`, or `self::sub($a, $b)` for a static method); bare calls are refused, only the contract method on `$this`/`self` may be called, and `$result` is not reserved; other-argument calls (`$this->add($a, $b) === $this->add($b, $a)`, nested calls) are accepted in `Ensures` and run again in sampled checks, discard inputs whose call arguments violate `Requires`, and are refused by `modelProof()` (no Lean translation). `checkContract()` registers a Pest test over deterministic seeded inputs meeting `Requires`, checks `Ensures` on the real result (exceptions/wrong result types fail, too few inputs fail, no `Ensures` refused), handles mapped value objects/factory/accessor construction and discarded inputs, and reports minimized failures with every call's arguments/result and condition source location; it counts as sampled test evidence, not a proof. Method-contract `modelProof()` evidence is at most `specification_consistent` (never method `proven`, never `isSuccessful()`); `propertyProof()` proves typed properties only and is not method-contract evidence. `ContractReport::isSuccessful()` requires at least one successful method-contract evidence item and no failed evidence, so typed-property proofs (`details.claim = typed_property`) and other model-only evidence (`details.modelOnly = true`) cannot make a contract report successful on their own; `assertPassed()` fails closed with an incomplete-report `ContractCheckFailed` whose `evidence` is `null` and whose message names the missing method-contract evidence (for example `sampledPhpCheck()`), while reports with a real failed item still carry that item in `ContractCheckFailed::$evidence`. Explicit result models for result-call postconditions are unsupported in 1.0 and fail closed. `VerificationOutcomeStatus::SpecificationConsistent` is a non-proof status serialized in report evidence with `passed = false`. |
| Lean runner and verification | **Stable** | `Pest\Formal\Lean` core (`LeanProject`, `LeanRunner`, results, diagnostics), `Pest\Formal\Verification\*` (`TheoremVerifier`, `AxiomPolicy`, results/outcomes), `Pest\Formal\Property\PropertyVerifier`. The Lean project is pinned to `v4.37.1`; `ProcessRunner` is an internal testing seam. `expect()`/`expectedProposition` terms are elaborated as closed `Prop`s in the root namespace with no checker-open namespaces (namespaced names must be qualified); elaboration failures are reported as `invalid_statement`. |
| Counterexamples and witnesses | **Stable** | `Witness` format v1 (`pest-formal-witness`), `Pest\Formal\Witness\*`, `Pest\Formal\Replay\*`, `Pest\Formal\Semantics\*`, bounded search/minimizer/replay in `Pest\Formal\Counterexample\*` except the opt-in Z3 search. |
| Self-verification conformance | **Stable** | `Pest\Formal\SelfVerification\*` fixture exporter, conformance runner/report/failure, PHP implementation adapter and implementation interface; sampled conformance is reported separately from universal Lean model proofs. Reviewed Lean manifest `lean/self-verification-manifest.json` and independent `scripts/verify-self-theorems.php` are versioned project inputs ([self-verification.md](self-verification.md)). |
| Refund model and conformance | **Stable** | `Pest\Formal\Refund\*` model/scenarios/replay/snapshots/history shrinking, `Pest\Formal\Conformance\*`, `conform()`, standalone `examples/refund`. Lean theorem specs and scenario format are versioned. |
| Stateful properties and arithmetic | **Stable** | `Pest\Formal\Stateful\*` commands/events/base-preservation obligations/exploration, `Pest\Formal\Arithmetic\*` unbounded model, PHP 8.4 bounds, safety obligations and differential suite. Arithmetic evidence is model-only, never PHP source translation. |
| Reports and CLI | **Stable** | `bin/pest-formal verify|replay|minimize`; exit codes `0` success/refuted, `1` verification/replay failure, `2` usage/config error, `3` empty selection; report schema `pest-formal-report` v1, check manifest `pest-formal-checks` v1; `Pest\Formal\Report\VerificationReport*`, `ReportCheck`, `ReportLocation`, `ReportDiagnostic`, `ReplayHint`, `ReportExitCode`, `ReportEvidenceKind`, `CheckManifest`, `CheckDefinition`, `CheckKind`. Report parsing accepts `specification_consistent` only for model evidence with `passed = false` and rejects forged passing variants. No timestamps; fields are versioned. |
| Pest integration | **Stable** | Composer plugin registration (`Pest\Formal\Plugin`), normal Pest tests/filtering and `--parallel` worker isolation; tested with Pest 5.4.x and 5.5.x. |
| PHP compatibility | **Stable** | PHP 8.4 and 8.5 on 64-bit Linux/POSIX; see [compatibility.md](compatibility.md). |
| PHPStan integration | **Stable, optional** | `Pest\Formal\Integration\PHPStan\DomainContractRule` is never auto-registered; configure it explicitly. Optional integration failure does not affect the core Pest plugin. |
| Z3 backend | **Experimental** | `Pest\Formal\Smt\*` and `Counterexample\Z3CounterexampleSearch` are opt-in only (ADR 0002), not Composer requirements, and never turn `unsat` into a proof. Pinned Z3 4.13.4 is optional and resolved only from the `Z3Solver` constructor argument, `FORMAL_Z3_BINARY`, or `z3` on `PATH`; the pre-freeze `Z3Solver::DEFAULT_BINARY` constant was removed before the 1.0 API freeze (#53). Output may change. |
| Source extraction / translation boundary | **Experimental** | `Pest\Formal\Source\*` extraction and model adapters are prototype research only; `TranslatedObligation` evidence is always experimental non-proof evidence while ADR 0001 says no-go. `PhpTargetPlatform` is a stable target description used by arithmetic. |
| Caching internals | **Internal** | `Pest\Formal\Cache\*` (`ArtifactCache`, fingerprint/payload classes) and `Pest\Formal\Support\TemporaryDirectory` are `@internal`; behavior is controlled through documented env/options and `docs/caching.md`. Cache schema `pest-formal-cache-artifact` v1 is an internal format. |

## Experimental reasons

- **Z3**: approved only as an opt-in adapter (ADR 0002). It is not required
to run Lean proofs; the main CI job installs pinned Z3 4.13.4 to exercise the
optional benchmark/adapter tests, solver-absent behavior is tested separately,
and search `unsat` remains search evidence rather than proof evidence.
- **Source extraction/translation**: ADR 0001 declares automatic translation of
PHP method bodies **no-go** for 1.0. Prototype extractors remain for research
and contract evidence, with explicit experimental flags and source locations.

## Deferred (not in 1.0)

| Item | Status and reason |
| --- | --- |
| Automatic PHP source translation | **Deferred / no-go** (ADR 0001). DSL properties and explicit model adapters are the supported proof boundary; loss of overflow/exception semantics makes translation unsound for 1.0. |
| Packagist publication and distribution-channel install | **Blocked** in [release-checklist.md](release-checklist.md) (#33): the `1.0.0` candidate is prepared on `main` in the canonical repository `andreapalladiokiv/pest-plugin-formal` and validated from a path repository and real `composer archive` dist archive; no registry publication, GitHub release or `v1.0.0` tag is performed pending maintainer authorization/credentials/registry decision. GitHub issue #33 was closed prematurely and needs reopening by a maintainer with upstream issue write access. |
| Support policy, deprecation process and final 1.0 manual | **Published** for 1.0 in [support-policy.md](support-policy.md), [manual.md](manual.md) and [troubleshooting.md](troubleshooting.md); clean manual fixture validation is part of tests/CI (#32). |
| Additional SMT solvers / general solver abstraction | **Deferred**; only the pinned opt-in Z3 adapter is approved. |
| PHP < 8.4, Pest below 5.4, unpinned Lean toolchains, Windows/non-POSIX | **Deferred / unsupported**; tests and process isolation rely on PHP 8.4+ features and POSIX process groups/Lean `v4.37.1`. |

## Breaking-change policy after 1.0

- Stable PHP classes/functions and CLI commands keep their signatures and exit
  codes; optional parameters may be added at the end.
- JSON report/manifest/witness schemas are versioned; readers reject unknown
  major versions instead of guessing.
- Experimental APIs may change between minor releases and always carry an
  explicit experimental flag/status in reports.
