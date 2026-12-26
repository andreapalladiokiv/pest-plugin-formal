# Proof-claims and trusted-computing-base audit (#31)

This document records the 1.0 proof audit. It traces every code path that can
emit a successful verification result to its evidence, assumptions, axiom
dependencies and translation limits; records the self-verification evidence
from #34; describes isolated CI execution; and lists the false-positive
findings resolved before claiming the candidate audited.

The audit covers the supported 1.0 surface in
[api-stability.md](api-stability.md). Experimental Z3 and source-extraction
paths are explicitly non-proof paths. The audit is executable: the adversarial
fixtures live in `fixtures/proof-audit/`, are exercised by
`tests/Feature/ProofAuditTest.php`, and run in CI through
`php fixtures/proof-audit/audit.php`.

## What counts as a successful verification result

A successful result means only the specific claim in the table below. Lean
proofs are universally quantified over the supported typed model; sampled PHP
checks and scenario conformance are finite executions; bounded exploration and
counterexample search never produce proofs.

| Path | Success signal | Evidence | Assumptions | Axiom dependencies | Translation limits |
| --- | --- | --- | --- | --- | --- |
| `TheoremVerifier::verify()` / `prove()` named theorem | `VerificationStatus::Verified`; `VerificationResult::isVerified()` | `lake build <module>`, then `driver.lean` inspects the exact declaration: exists, kind `theorem`, expected proposition (when supplied) elaborates and is definitionally equal (`isDefEq`), and `Lean.collectAxioms` returns only allowed axioms | Lean project sources/imports are trusted inputs; pinned `lean-toolchain` (`v4.37.1`); Lean kernel/elaborator/tactics; project `.lake` build is serialized by a project lock; without `expect()`/`expectedProposition` the theorem's own type is accepted | Default allowlist `propext`, `Classical.choice`, `Quot.sound`; `sorryAx` is always rejected even if explicitly allowlisted; any other axiom requires an explicit `AxiomPolicy` allowlist | No PHP translation. `expect()` compares definitional equality, not source text; its term is elaborated in the root namespace with no checker-open namespaces (so user root types such as `Expr` are not ambiguous with `Lean.Expr`; namespaced names must be qualified, and elaboration failures are `invalid_statement`); an omitted expected proposition asserts only that the named declaration is a theorem. Cached verdicts are validated against request, theorem invariants and policy; `ArtifactCache` checksums detect corruption, not a malicious writer with local write access |
| `PropertyVerifier::verify()` typed property | `Verified` after main obligation and contradiction probe/satisfiability check | Deterministic hygienic `LeanObligationGenerator` theorem for `assumption → conclusion` verified with its exact generated expected proposition; then a contradiction probe checks `assumption → False`. A failed/killed/undecided probe never verifies; a tactic failure must be accompanied by a concrete satisfying assignment rechecked by `DeclaredSemantics`, otherwise the result is `satisfiability_unknown`. Bounded concrete search derives integer variables from linear equalities, propagates lower/upper bounds through linear inequality chains and enumerates candidate tuples in a balanced deterministic order instead of holding early variables at one value, pruning tuples that violate linear conjuncts before the authoritative `DeclaredSemantics` recheck; an optional `->satisfiedBy(...)` assignment is validated first, rechecked by `DeclaredSemantics`, and fails closed as `invalid_statement` with the assignment and reason (non-satisfying, missing, unknown or wrong type) instead of falling back to search | DSL closures are parsed symbolically from source, never executed; unbounded mathematical `Int`, `Bool`, finite enums with exhaustive `match`; parser rejects unsupported syntax fail-closed; proof tactic (`(try simp_all) <;> omega`; enum case split + `(try simp_all)`/`decide`/`contradiction`) must close the generated obligation; empty finite enum domains are rejected as `invalid_statement`/`invalid_specification` | Same `AxiomPolicy` as named verification (standard allowlist by default, `sorryAx` reserved) | Supported DSL fragment only; no PHP source translation; unbounded integers are not PHP 64-bit overflow/exception semantics; contradiction probe is a Lean tactic proof, not a complete satisfiability decision procedure — detected contradictions return `ContradictoryAssumptions`, concrete bounded-search or supplied witnesses are rechecked by `DeclaredSemantics` to accept satisfiability, and undecidable/unsupported contradiction forms without a concrete witness return `satisfiability_unknown` (never `verified`, not cached) with actionable next steps; probe toolchain/process failures are propagated, never treated as “no contradiction” |
| `ContractEvidenceReporter::modelProof()` | Never a successful method-contract verdict: `status = specification_consistent`, `experimental = false`, `isSuccessful() = false` for a verified result-independent property; `unsupported`/underlying failure status for result-dependent postconditions | Requires property bindings/types corresponding to the contract parameters and result (a non-parameter result binding whenever `Ensures` calls the method for its result), property assumptions covering only contract `Requires` clauses, property conclusion canonically corresponding to contract `Ensures`, an accepted `VerificationResult` (`isVerified()`), declaration and expected proposition equal to the property's generated obligation, and no stale source change when `currentSource` is supplied. A postcondition calling the method for its result requires an explicit result model, which is unsupported in 1.0 and fails closed (`unsupported` if the property verifies; underlying failure status otherwise) | Contract `Requires` assumptions, the property's own assumption and explicit extra assumptions are reported; the caller supplies the current method source to detect a changed body; `details` records `claim = specification_consistency`, `methodVerified = false`, `resultConstrained` and `resultModel = unsupported` | Axioms were checked when the `VerificationResult` was produced; the reporter does not re-run Lean or re-evaluate a policy | Contract specification consistency only (`Requires -> Ensures` over the typed model for a postcondition that does not name the result by calling the method); never a proof of the PHP method body or returned value. A result-independent postcondition is not presented as method evidence, and no explicit result model is verified against PHP. Mapped value-object conditions and extra method calls fail closed as `unsupported` (no Lean translation); integer literal multiplication is translated as linear arithmetic for `omega`, non-literal products are rejected at parse/validation. Without `currentSource` freshness is the caller's assertion; model-only evidence does not claim PHP source translation |
| `ContractEvidenceReporter::propertyProof()` (`@internal`) | Typed-property `ContractEvidence` `status = proven`, `experimental = false`, `isSuccessful() = true` only for a verified typed property obligation; never method-contract evidence and never makes `ContractReport::isSuccessful()` true on its own | Same property/result correspondence, `isVerified()`, declaration/proposition and stale-source checks as `modelProof()` | Same assumptions and freshness contract | Same verifier axiom policy | Typed property proof only (internal, used by self-verification reporting-policy conformance); `details.claim = typed_property` and `methodVerified = false`, never a PHP method body or result proof. `ContractReport` success requires at least one successful method-contract evidence item and no failed evidence, so typed-property and model-only evidence cannot make a contract report successful; `assertPassed()` fails closed when only such evidence is present |
| `ContractEvidenceReporter::arithmeticSafety()` | `ContractEvidence` kind `model_proof` with `status = proven`, `details.modelOnly = true` | `ArithmeticSafetyReport::isVerified()` — precondition satisfiability established by the shared contradiction probe/concrete-witness check (a contradictory precondition yields `contradictory_assumptions` with no verified obligations, an undecided one yields `satisfiability_unknown`, and probe toolchain/process failures propagate), non-empty range/valid-divisor obligations, every result accepted by `TheoremVerifier`, report specification equal to the supplied name/bindings/expression/precondition, and every result matching the generated obligation | Explicit arithmetic expression and precondition; unbounded integer model; source extraction status is recorded but never upgrades the claim | Same verifier axiom policy | Model-only unbounded arithmetic safety; not PHP 64-bit runtime or source-translation evidence (ADR 0001 no-go); vacuous preconditions are rejected instead of proving obligations vacuously |
| `ContractEvidenceReporter::translatedObligation()` | Never successful under ADR 0001 | Current assessment is `no_go` with empty supported syntax; returns `unsupported`, `experimental = true` even for a hypothetical verified result. An approved translation also requires extraction source target/file/fingerprint and bindings/types to match the contract, and current source when supplied | Prototype extraction only | None while no-go | No PHP source translation; a future approved translation requires a new ADR and differential validation |
| `ContractEvidenceReporter::sampledPhpCheck()` | `isSuccessful() = true` only for status `unknown` with at least eight checked samples or an exhaustively tried finite domain and failed = 0; passing status remains `unknown` | Real PHP callable executed on concrete normalized samples (`int`/`bool`/strict enum cases or structurally mapped value objects built through mapping constructor/factory/accessors); preconditions/postconditions evaluated with `DeclaredSemantics` including nested mapped-field access and literal constant multiplication; extra method calls in `Ensures` run the callable again and discard inputs whose call arguments violate `Requires`; deliberate `Exception` constructor/factory refusals discard counted/shown inputs while PHP `Error`s fail as `php_error`; failures report PHP source location, failed condition location and every call's arguments/result | Concrete sample inputs satisfying `Requires`; PHP runtime behavior on those inputs; explicit `ValueObjectMappingRegistry` for mapped objects | None | Sampled evidence, never a universal proof; fewer than eight checked samples (including zero) is `unsupported` unless a finite `Requires` domain was exhausted; exceptions, PHP construction `Error`s and wrong result types are failures; `isSuccessful()` requires status `unknown` and means the sampled check passed, not that a contract was proved; `modelProof()` refuses contracts with extra-call or mapped value-object conditions |
| `checkContract()` / `ContractChecker` | Passes only through a passing `sampled_php_check` (status `unknown`) from `ContractEvidenceReporter::sampledPhpCheck()` with at least eight checked inputs or an exhaustively tried finite domain; output states it is a test, not a proof | Deterministic seeded input generation meeting `Requires` (including object/nested field extremes, mapped value-object field generation, deliberate refusal discards and bounded near-boundary expansion), real PHP method calls, `ContractEvidenceReporter::sampledPhpCheck()` evidence and `WitnessMinimizer` shrinking preserving the failure (field-by-field recursively for nested mapped objects); contracts without `Ensures` refused; too few inputs fail; exceptions, PHP construction `Error`s and wrong result types fail | Same as sampled PHP check plus concrete generated/user inputs and seed; explicit `ValueObjectMappingRegistry` for mapped value objects | None | Sampled test evidence only; never a universal proof; method must be side-effect free because it is called many times; mapped value-object conditions have no Lean model proof (`modelProof()` fails closed); non-literal multiplication is rejected everywhere |
| `StatefulObligationVerifier` / `StatefulProofReport` | `isVerified() = true` | Non-empty base/preservation obligations generated from the explicit stateful specification and verified by `TheoremVerifier` in a real Lean project | User-supplied stateful specification/model; generated Lean source | Verifier axiom policy | Inductive obligations prove the model transition system, not PHP code; bounded exploration is separate, labelled not a proof, and does not establish `isVerified()` |
| `ValueObjectLeanVerifier` / `ValueObjectModelReport` | `isVerified() = true` | Non-empty generated structural extensionality declarations verified by `TheoremVerifier` | Explicit field mapping/registry and generated Lean model | Verifier axiom policy | Model-only structural equality; not PHP source translation |
| `ProofDefinition::assertVerified()` / `prove()` Pest tests | Passes only when verifier result `isVerified()`; otherwise throws `ProofVerificationFailed` | Delegates to `TheoremVerifier` / `PropertyVerifier`; policy is standard allowlist | Same as the delegated verifier | Standard allowlist; `sorryAx` rejected | Same as delegated verifier |
| `VerificationReportRunner` / `bin/pest-formal verify` | `ReportCheck::passed = true` and exit code `0` for required successes | `passed` is exactly `VerificationResult::isVerified()` (strengthened invariants); check manifest and spec loading fail closed; parse/spec errors become `invalid_specification`; optional failures do not fail exit code | Manifest paths, Lean project and spec files are trusted local inputs | Per-check `AxiomPolicy` or default | Versioned report v1 reports the result; parsing a JSON report later is not re-verification |
| `ScenarioConformanceRunner` / `RefundHistoryConformance` / `RefundHistoryComparator` | `ConformanceReport::isSuccessful()` / `SplitComparisonReport::isSuccessful()` | Independent PHP implementation replayed against exported model scenarios/histories; non-empty scenario/step counts must all complete and match | Scenario fixture/history and PHP implementation are trusted inputs; counts are sampled scenarios | None (not Lean proof evidence) | Finite scenario conformance, not universal proof; failures include replay commands |
| `SelfVerificationConformanceRunner` | `SelfVerificationConformanceReport::isSuccessful()` | Non-empty translation/assignment/reporting samples all match; actual PHP translator, semantics, policy, reporter and bounded search are compared with Lean-exported samples | Exported Lean fixture samples; PHP implementation adapter | Samples cover allowed/rejected axioms; universal Lean model proofs are checked separately | Sampled PHP conformance only; never merged into the universally quantified Lean model proofs |
| `CounterexampleReplay` / `PhpReplay` / `BoundedCounterexampleSearch` | `Refuted` (a successful replay/refutation, not a proof) | Fresh witness matches the property fingerprint and replays as `assumption = true ∧ conclusion = false` under `DeclaredSemantics`; optional PHP predicate classification; failures remain failures | Property semantics and witness metadata; PHP predicate for divergence classification | None | Refutation evidence only; `SearchResult` forbids `Proven`; bounded search exhaustion/timeouts stay `unknown`/`timeout`; Z3 `unsat` remains search evidence |
| `DomainContractValidator` / `domainContract()` | `DomainContractReport::isValid()` | Static resolver diagnostics empty; names, fields, enum cases and operand types resolved before Lean | Domain mapping registry and PHP source reflections | None (no Lean proof) | Validation of contract references, not a proof of implementation behavior |

## False-positive findings resolved in this audit

The audit exercised adversarial fixtures against the real PHP code, not just
documentation checkboxes. The following false-positive/under-classification
findings were found and fixed in code:

1. **Malformed or mismatched verification results were treated as proven by
   contract evidence reporting.** `ContractEvidenceReporter::modelProof()` and
   `translatedObligation()` computed `$proven = ... && $result->isVerified()`,
   but still passed the original mapped status (`proven`) to `ContractEvidence`
   when `isVerified()` was false. A `VerificationResult` with status `verified`
   but no/mismatched inspection therefore produced `status = proven`,
   `isSuccessful() = true` with a failure summary. The reporter now maps an
   unaccepted verified result to `invalid_specification`; `modelProof()` also
   requires the result's declaration and expected proposition to match the
   property's generated obligation.
2. **`VerificationResult::isVerified()` trusted only a non-null inspection.**
   It now requires `status = verified`, theorem kind, the inspection name equal
   to the requested declaration, a non-empty rendered proposition, no expected
   proposition elaboration error, no disallowed axioms, no `sorryAx`
   dependency, and matching expected-proposition evidence (`statementMatches`
   true when an expected proposition was requested, and never false).
   `VerificationOutcome::fromVerificationResult()` also maps a malformed
   verified result to `invalid_specification` instead of `proven`.
3. **Stale or copied cache artifacts could be accepted across requests.**
   `ProofVerificationCache` validated only the envelope, decoded shape and
   unframed payload checksum. `TheoremVerifier` now passes an acceptance
   predicate requiring the cached module, declaration and expected proposition
   to match the current request; verified entries must pass strengthened
   `isVerified()` and the current `AxiomPolicy`. A copied artifact for a
   different declaration is rejected, recomputed and overwritten; a changed
   source changes the fingerprint and is never served stale. Cache checksums
   remain an integrity check for accidental corruption, not a defense against
   a malicious local writer.
4. **Vacuous assumptions are classified fail-closed.** Adversarial integer and
   equality contradictions return `contradictory_assumptions`
   (`isVerified() = false`). Boolean obligations use sound propositional
   simplification (`try simp_all`) before `omega`, so Boolean properties such
   as `a && b → a` and `a → true` prove, while Boolean contradictions such as
   `a && false` or `x > 0 && false` reach the contradiction probe and return
   `contradictory_assumptions` rather than `proof_failed`. Empty finite enum
   domains (for example `enum Nothing {}`) are rejected before Lean as
   `invalid_statement`/`invalid_specification` instead of vacuously proving
   `assumption → False`. A crashed, killed, timed-out or toolchain-failed probe
   is never treated as “no contradiction found” and its failure is never cached
   as a proof. Lean tactic failure on a contradiction probe is distinguished
   from process/toolchain failure and from generated-source elaboration errors:
   a concrete satisfying assignment found by bounded search (or a supplied
   model) must be rechecked by `DeclaredSemantics` before satisfiability is
   accepted; if no witness is established (for example the bounded Diophantine
   region with no integer solutions that `omega` cannot decide), the result is
   `satisfiability_unknown` and never `verified`. The contradiction probe
   remains a tactic proof limited to the supported fragment, not a general
   satisfiability oracle.
5. **Unsupported property syntax and generated-source failures are classified
   correctly.** Multiplication, Boolean negation, function calls and loose
   comparisons throw `ParseException` with a `file:line:column` span. The
   verification report runner now classifies `ParseException` as
   `invalid_specification` (previously generic `process_failure`), still
   required-failing with exit code `1` and `passed = false`. Generated Lean
   types/constructors/fields use fixed `PestFormalEnum_`, `case_`,
   `PestFormalValueObject_` and `field_` prefixes so PHP names such as `Type`,
   `Option` or a `Rec` case cannot collide with Lean keywords, core
   declarations or auto-generated recursors. If generated source still fails to
   elaborate (syntax, unknown identifier or duplicate declaration diagnostics),
   property verification reports `elaboration_failed`, not a tactic
   `proof_failed`; only recognized tactic diagnostics become `proof_failed`.
6. **Empty/partial conformance counts could look successful.**
   `ConformanceReport::isSuccessful()` now requires non-empty scenarios/steps
   with every scenario and step completed and passed; the self-verification
   conformance report requires non-empty sample categories and exact matched
   counts with no failures. Sampled PHP conformance remains labelled separate
   from proofs.
7. **Self-verification PHP adapter alignment.** The reporting-policy adapter
   preserves the requested declaration/proposition in the constructed result
   and inspection instead of fabricating evidence for its own property
   obligation; `ContractEvidenceReporter` therefore rejects complete evidence
   for an unrelated request as `invalid_specification`. The Lean model records
   the generated property identity (`propertyDeclaration`/`propertyProposition`)
   and bounded-search outcome (`refuted`, `unknown`, `timeout`,
   `invalid_specification`) so search-only evidence matches PHP behavior. Both
   PHP and Lean check generated property identity before freshness and axioms,
   then map every search-only outcome explicitly. Review checks `incomplete`
   status before mismatch/freshness/axioms to match the Lean `reportPolicy`
   ordering. The Lean hygiene renderer now applies the
   same underscore-trimming sanitization as the PHP generator, exercised by
   underscore/collision-prone samples. The green conformance counts are `4/4`
   translation, `9/9` assignment and `17/17` reporting samples.

8. **Method-contract model proofs could report `proven` without saying
   anything about the method (issue #41).** `ContractEvidenceReporter::modelProof()`
   took a verified `Requires -> Ensures` model obligation and called it
   `proven` method evidence; a postcondition that did not constrain the method
   result (for example `0 <= $b` already assumed by `Requires`) was reported
   as successful even for a method that always throws, while a real
   postcondition such as `$this->sub($a, $b) === $a - $b` could not be proved with a
   free result binding.
   `modelProof()` now reports at most `specification_consistent`
   (`details.claim = specification_consistency`, `details.methodVerified =
   false`, `isSuccessful() = false`, report `passed = false`), explicitly
   stating that it is not evidence about the PHP method body or returned value.
   Result-dependent postconditions require explicit result models, which are
   unsupported in 1.0: explicit result-model assumptions are rejected and
   verified result-dependent properties map to `unsupported`. Typed property proof evidence is exposed
   only through internal `propertyProof()` (`details.claim = typed_property`)
   for self-verification reporting-policy samples; it still makes no method
   claim. Both issue rows are regression tests, and the new
   `specification_consistent` status is accepted by report parsing only with
   `passed = false`.

9. **Bounded satisfiability search missed simple assignments (issue #45).**
   `SatisfyingAssignmentSearch` previously used a depth-first Cartesian product
   that held early variables at `0` until the assignment budget ran out, and
   never derived equality-defined variables such as `gross === net + 30 + 7`.
   It now derives integer variables defined by linear equalities from the
   remaining variables, propagates sound interval bounds through chains of
   linear inequalities (including offsets) to prune and order candidates, and
   enumerates candidates in a balanced deterministic order (synchronized
   ranks, single-variable sweeps, then diagonal tuples by candidate rank).
   Candidate tuples violating a linear conjunct are pruned before the
   authoritative `DeclaredSemantics` recheck. The optional
   `->satisfiedBy(...)` DSL assignment is rechecked by `DeclaredSemantics` and
   never establishes satisfiability when invalid; an invalid supplied
   assignment fails closed as `invalid_statement` without falling back to
   bounded search (#50). `satisfiability_unknown`
   now explains how to supply an assignment, simplify assumptions or use the
   opt-in Z3 adapter. Impossible/contradictory assumption regressions from #38
   and #39 still fail closed (never `verified`), and the five-variable and
   equality-derived properties are real-Lean regression tests.
10. **Typed property proofs could make a contract report successful for a method
   that always throws (issue #47).** `ContractEvidenceReporter::propertyProof()`
   was public and its `proven`/`isSuccessful()` evidence was accepted by
   `ContractReport`, so a result-independent typed property proof could make an
   always-throwing method's report successful. `propertyProof()` is now
   `@internal` (self-verification reporting-policy conformance only), and
   `ContractReport::isSuccessful()` requires at least one successful
   method-contract evidence item and no failed evidence: typed property proofs
   (`details.claim = typed_property`) and other model-only evidence
   (`details.modelOnly = true`) cannot supply contract success, and
   `assertPassed()` fails closed when only such evidence is present.
   `docs/api-stability.md` records this decision before the public API freeze;
   the always-throwing `Broken` fixture and throwing-contract tests lock it.
11. **Invalid supplied satisfying assignments were silently ignored (issue
   #50).** `SatisfyingAssignmentSearch::find()` previously discarded an invalid
   `->satisfiedBy(...)` assignment and started bounded search, so a verified
   property never mentioned that the user's example was wrong. Supplied
   assignments are now validated before Lean/search and fail closed as
   `invalid_statement` with the assignment and reason shown (non-satisfying,
   missing variable, unknown variable or wrong type), without fallback search.
   Valid assignments are still rechecked by `DeclaredSemantics` and remain
   excluded from the property identity/fingerprint; regression tests cover the
   issue reproduction and every invalid category.

After these fixes the adversarial script passes:

```
$ php fixtures/proof-audit/audit.php
Proof audit adversarial fixtures passed: vacuous assumptions, mismatched declarations, stale artifacts and unsupported syntax fail closed.
```

`tests/Feature/ProofAuditTest.php` additionally verifies malformed inspection
kinds/names/axioms, `sorryAx`, copied cache artifacts for a different
declaration, source invalidation after editing Lean source, stale method-source
evidence, unsupported syntax spans and the report runner `invalid_specification`
path.

## Self-verification review (#34)

The #34 self-verification work was reviewed as part of this audit and remains
green after the fixes above:

- `lean/Formal/SelfVerification.lean` contains independent reference semantics
  (`eval*`) and modeled translation/reporting definitions; structural induction
  proves `leanTranslateInt_eq_evalInt` and `leanTranslateBool_iff_evalBool`;
  the implication theorems cover assumptions and implication; reporting-policy
  theorems cover mismatched declaration/proposition, stale evidence, rejected
  axioms, `sorryAx`, timeout, search-only and incomplete evidence, plus
  property-identity mismatch, unrelated complete evidence and refuted
  search-only evidence.
- The independent Lean checker reviews 15 required theorems from
  `lean/self-verification-manifest.json`. Actual recorded output of
  `php scripts/verify-self-theorems.php --manifest=lean/self-verification-manifest.json --project=.`:
  all 15 `PASS` lines with axioms `[propext]` for translation theorems and
  `[propext, Classical.choice, Quot.sound]` for reporting theorems, ending with
  `Self-verification manifest check passed: 15 theorem(s) matched reviewed
  names, types and allowed axioms.` The independent script loads no Composer
  autoloader, no plugin class and no proof cache; it elaborates expected types
  and checks `collectAxioms` directly in Lean.
- Sampled PHP conformance passes its separate counts:
  `Self-verification conformance: 4/4 translation samples, 9/9 assignment samples, 17/17 reporting samples matched (sampled PHP conformance; separate from universally quantified Lean model proofs)`.
- The three red mutations from #34 were re-run and fail as documented:
  - `SELF_VERIFICATION_MUTANT=reversed-comparison`: exit `1`, `Kind: translation`, `Sample: refund-cap`, expected `≤`/`<` observed `≥`/`>`, `2 divergence(s)`.
  - `SELF_VERIFICATION_MUTANT=timeout-as-proven`: exit `1`, `Kind: reporting`, `Sample: timeout`, `Expected: timeout`, `Observed: proven`, `15/17 reporting samples matched`.
  - `SELF_VERIFICATION_MUTANT=skipped-theorem`: exit `1`, `PASS Skipped.present` and `FAIL Missing required theorem: Skipped.required`.
  Reproduction commands and the fixture files are in
  [self-verification.md](self-verification.md) and
  `fixtures/self-verification/check.php`; run them inside an environment with
  Lean available (CI does this with the pinned toolchain).
- Remaining model/PHP gaps (finite conformance sampling, unsupported enum/match
  coverage, rendering hygiene sampling, reporting abstraction, trusted manifest
  review, vacuous-assumption semantics and empty-enum rejection) are listed in
  [self-verification.md](self-verification.md#remaining-gaps-between-model-and-php)
  and remain explicitly outside the proof claims.

## Trusted computing base

The trusted components for proof claims are:

- The pinned Lean 4.37.1 toolchain installed through elan (`lean-toolchain`),
  including its kernel, parser, elaborator, standard library and tactics
  (`omega`, `simp`, `decide`, `contradiction`) and `Lean.collectAxioms` /
  `isDefEq` implementation.
- The `driver.lean` protocol and `LeanRunner` process invocation, including
  bounded timeouts, process cleanup and fail-closed classification: only
  source-located Lean error diagnostics for the checked project produce cached
  elaboration/tactic failures; source diagnostic text, identifiers and paths do
  not count as environment failure evidence; killed processes,
  I/O/environment errors and unrecognized build output are `process_failure`
  and recomputed; `.lake` build
  outputs and project locks on the local filesystem.
- The repository's Lean model definitions and the reviewed theorem manifest
  (`lean/self-verification-manifest.json`) for self-verification.
- PHP 8.4/8.5 runtime, `nikic/php-parser`, Composer and the package code; PHP
  source closures are parsed symbolically, not executed for symbolic
  properties, but contract/sampled-PHP checks do execute user PHP as documented.
- User-supplied Lean projects, property specs, contracts, scenario fixtures,
  histories and callbacks are trusted inputs. The verifier checks the requested
  declaration/proposition/axioms but does not prove that a user's Lean project
  or specification matches a business requirement.
- The local cache directory is trusted local storage with corruption checks and
  request validation; it is not a cryptographic defense against an attacker who
  can rewrite both cache payloads and checksums.
- CI runner, SHA-pinned checkout/setup actions and the pin-and-checksum-verified
  elan/toolchain installation in `.github/actions/setup-elan`.

What is not proved: the correctness of the Lean kernel/elaborator/OS, PHP
runtime or third-party packages; PHP source translation equivalence (ADR 0001
no-go); completeness of the contradiction probe, bounded search, Z3 or
conformance scenarios; and freshness of method source when callers omit
`currentSource`.

## Isolated CI execution

`.github/workflows/ci.yml` runs the audit-relevant jobs on clean Ubuntu
runners:

- `php-and-lean` installs PHP 8.4, elan/Lean, builds `Formal`, runs the full
  Pest suite (including `ProofAuditTest` and `SelfVerificationTest`), runs the
  self-verification green/red mutation checks, and runs
  `php fixtures/proof-audit/audit.php`.
- `self-verification-independent` runs in a separate job after `php-and-lean`
  in a fresh checkout. It explicitly asserts that no `vendor/` and no
  `.formal-cache/` exist before and after the run, then builds `Formal` and
  invokes `scripts/verify-self-theorems.php` directly. It does not consume the
  plugin's verdicts or cached proof results, and fails if any required theorem
  is missing, mistyped, not a theorem or uses a disallowed axiom.
- The clean consumer, quickstart green/red, refund conformance, refund history
  example, integer differential, domain contract, compatibility matrix and
  release-candidate jobs exercise the remaining success/refutation paths in
  fresh Composer projects and clean fixtures; their expected failure cases fail
  closed rather than turning refutations/timeouts into proofs.

## Audit conclusion

Within the documented supported fragment and trusted computing base, every
path that can emit `verified`/`proven` has been traced above and the
false-positive findings were fixed in code and locked by executable adversarial
tests. Method-contract `modelProof()` cannot emit method `proven`; it reports at
most specification consistency and fails closed on explicit result models.
Remaining gaps are explicit limitations, not unchecked proof claims:
automatic PHP source translation is no-go, sampled checks/conformance are not
proofs, contradiction probing is incomplete outside its tactic fragment,
method-source freshness depends on supplying `currentSource`, and the cache is
local trusted storage. Release #32/#33 documentation and tagging decisions are
tracked separately.
