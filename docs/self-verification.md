# Self-verification of translation and proof reporting

Issue #34 turns Pest Formal's own verification boundary on itself. It has two
distinct parts:

1. **Universally quantified Lean models and proofs** in
   [`lean/Formal/SelfVerification.lean`](../lean/Formal/SelfVerification.lean),
   checked by Lean and by the plugin from source.
2. **Sampled PHP conformance** comparing the actual PHP obligation translator,
   declared-semantics replay, axiom policy, evidence reporter and bounded search
   with samples exported by those Lean models. Sampled conformance is reported
   separately and is never presented as a universal proof.

The independent CI job in `.github/workflows/ci.yml` checks a reviewed theorem
manifest directly with pinned Lean after a clean build. It does not load the
plugin, consume its verdicts or read `.formal-cache/`.

## What is proved in Lean

The model defines an independent reference semantics for the supported
integer/Boolean expression fragment:

- integer literals, variables, `+` and `-` over mathematical `Int`;
- Boolean literals, Boolean variables, comparisons `<`, `≤`, `>`, `≥`, `=`,
  `≠`, and `∧`;
- well-typed assignments mapping integer variables to `Int` and Boolean
  variables to `Bool`;
- obligations `assumption → conclusion`.

`evalInt`, `evalBool` and `evalCompare` are the reference semantics.
`leanTranslateInt`, `leanTranslateBool`, `leanTranslateObligation` and
`leanCompare` model the meaning of syntax emitted by the obligation generator.

The following properties are proved (exact checked names appear in the reviewed
manifest [`lean/self-verification-manifest.json`](../lean/self-verification-manifest.json)):

| Theorem | Statement |
| --- | --- |
| `Formal.SelfVerification.leanTranslateInt_eq_evalInt` | For every integer expression and assignment, modeled Lean integer translation equals reference evaluation. |
| `Formal.SelfVerification.leanTranslateBool_iff_evalBool` | **Structural induction on `BoolExpr`**: for every Boolean expression and every well-typed assignment, the modeled Lean proposition holds iff reference evaluation returns `true`. |
| `Formal.SelfVerification.leanTranslateObligation_iff_evalObligation` | The modeled translated implication is equivalent to reference obligation truth for every assignment, including assumptions and implication. |
| `Formal.SelfVerification.translated_obligation_sound` | For every assignment, if the assumption evaluates to `true` and the modeled translation of the implication holds, the conclusion evaluates to `true`. |
| `Formal.SelfVerification.reportPolicy_proven_iff` | `reportPolicy` emits `Proven` iff the evidence status is `complete`, it is fresh, declaration and proposition exactly match the request, the generated property obligation identity matches the request, and every transitive axiom is accepted. |
| `Formal.SelfVerification.reportPolicy_proven_implies_complete_requested_evidence` | The forward soundness direction of the reporting policy, stated as a conjunction of all required conditions. |
| `Formal.SelfVerification.mismatched_declaration_not_proven` | A different declaration can never be reported as `Proven`. |
| `Formal.SelfVerification.mismatched_proposition_not_proven` | A different proposition can never be reported as `Proven`. |
| `Formal.SelfVerification.rejected_axiom_not_proven` | Evidence containing a disallowed axiom can never be reported as `Proven`. |
| `Formal.SelfVerification.sorry_dependency_not_proven` | Any transitive dependency on `sorryAx` can never be reported as `Proven`, even if `sorryAx` is listed as allowed. |
| `Formal.SelfVerification.stale_evidence_not_proven` | Stale evidence (`fresh = false`) can never be reported as `Proven`. |
| `Formal.SelfVerification.timeout_evidence_not_proven` | Timeout evidence can never be reported as `Proven`. |
| `Formal.SelfVerification.search_only_evidence_not_proven` | Search-only evidence can never be reported as `Proven`. |
| `Formal.SelfVerification.incomplete_evidence_not_proven` | Incomplete evidence can never be reported as `Proven`. |
| `Formal.SelfVerification.complete_requested_evidence_is_proven` | The concrete complete, fresh, matching, allowed-axiom sample is reported as `Proven`. |

The reporting model also contains concrete `decide`-checked transitions
(`timeout_sample_is_timeout`, `search_only_sample_is_unknown`,
`search_only_refuted_sample_is_refuted`, `search_only_timeout_sample_is_timeout`,
`search_only_invalid_sample_is_invalid`, `stale_sample_is_unsupported`,
mismatched/rejected samples) used by the fixture exporter and documentation. Proved theorems use no `sorry` and no custom
axioms; their dependencies are a subset of the allowed standard axioms
`propext`, `Classical.choice` and `Quot.sound`.

The modeled reporting policy `reportPolicy` mirrors the PHP outcome vocabulary:
timeout → `timeout`; search-only evidence maps the bounded-search outcome
(`refuted` → `refuted`, `unknown` → `unknown`, `timeout` → `timeout`,
`invalid_specification` → `invalid_specification`); incomplete → `unknown`;
mismatched declaration/proposition or generated property declaration/proposition
→ `invalid_specification` (before freshness/axioms); stale → `unsupported`;
rejected axiom → `invalid_specification`; only complete, matching, fresh,
accepted evidence → `proven`.

## Bootstrap and trusted components

### Reproducing the bootstrap

From the repository root with Lean `v4.37.1` installed through elan:

```bash
lake build Formal
lake env lean --run lean/Formal/SelfVerificationFixture.lean
vendor/bin/pest --colors=never tests/Feature/SelfVerificationTest.php
php scripts/verify-self-theorems.php \
  --manifest=lean/self-verification-manifest.json \
  --project=.
```

Order of trust/bootstrap:

1. `lean-toolchain` pins `leanprover/lean4:v4.37.1`; CI installs elan and
   builds `Formal` from a fresh checkout with no downloaded Lean packages.
2. `lake build Formal` elaborates `lean/Formal/SelfVerification.lean` and checks
   every proof in the Lean kernel.
3. The plugin's test suite runs from source (`TheoremVerifier` with caching
   disabled for the manifest loop), verifies the listed declarations and their
   expected types, checks theorem kind and rejects disallowed axioms.
4. `scripts/verify-self-theorems.php` runs in the separate
   `self-verification-independent` CI job **after** the plugin job, in a fresh
   checkout without Composer installation, `.formal-cache/` or plugin code. It
   builds `Formal` itself with `lake build Formal`, generates a standalone Lean
   check file from the reviewed manifest and invokes `lake env lean` directly.
5. The independent Lean check resolves every required declaration, confirms it
   is a theorem, parses and elaborates the reviewed expected type, compares it
   with the declaration type using definitional equality (`isDefEq`), collects
   transitive axioms with `Lean.collectAxioms`, rejects `sorryAx`, and fails if
   any required theorem is missing or any axiom is outside the manifest's
   `allowedAxioms`.

If a theorem proof or statement changes intentionally, update
`lean/self-verification-manifest.json` in the same reviewed change. Do not
derive the manifest from a plugin verdict; it is the reviewed input to the
independent check.

### Trusted components

- The pinned Lean kernel, parser/elaborator, standard library and proof
  tactics (`simp`, `omega`, `decide`) used to check the model and the
  independent manifest check, subject to the allowed standard axioms.
- The Lean model definitions themselves (`eval*`, `leanTranslate*`,
  `reportPolicy`) as the specification of the fragment and reporting policy.
- `lean/self-verification-manifest.json` as the reviewed list of required
  theorem names, expected types and allowed axioms.
- PHP's standard library and process launching in
  `scripts/verify-self-theorems.php`; the independent job runs no Composer
  autoloader and no plugin class.
- The CI runner, SHA-pinned checkout action and checksum-verified pinned
  elan/toolchain installation in `.github/actions/setup-elan`.

## Sampled PHP conformance (separate from proofs)

The plugin exposes a conformance API under `Pest\Formal\SelfVerification`:

- `SelfVerificationExporter` runs `lean/Formal/SelfVerificationFixture.lean`
  and parses its JSON samples. Expected values are computed by the Lean model:
  rendered propositions from the modeled syntax, reference evaluation of the
  reviewed assignments, and `reportPolicy` outcomes.
- `PhpSelfVerificationImplementation` builds the actual typed expression from
  each exported AST and calls the real `LeanObligationGenerator`, the real
  `DeclaredSemantics` replay, `AxiomPolicy`, `ContractEvidenceReporter`
  (specifically internal `propertyProof()` for the typed-property
  reporting-policy samples, never `modelProof()`'s weaker
  contract-specification claim) and `BoundedCounterexampleSearch`.
- `SelfVerificationConformanceRunner` compares those sampled PHP results with
  the Lean samples and returns a `SelfVerificationConformanceReport`.

The current report is:

```
Self-verification conformance: 4/4 translation samples, 9/9 assignment samples, 17/17 reporting samples matched (sampled PHP conformance; separate from universally quantified Lean model proofs)
```

The reported samples cover the refund-cap obligation (including assumptions and
implication), a mixed Boolean/integer expression with negative literals and
`≠`, Boolean literals, underscore/collision-prone hygienic names, and reporting
cases: complete requested evidence, complete evidence for an unrelated request
(rejected as `invalid_specification`), mismatched declaration, mismatched
proposition, mismatched generated property declaration/proposition (including
mismatch winning over stale freshness), rejected custom axiom, `sorryAx` even
when allowlisted, explicitly trusted custom axiom, stale evidence, timeout,
search-only evidence for all bounded-search outcomes (`refuted`, `unknown`,
`timeout`, `invalid_specification`) and incomplete evidence.

These samples are finite integration checks of the PHP implementations. They
do **not** upgrade the Lean universal theorems to claims about PHP source
translation, and they are never merged into the Lean theorem proof verdicts.

## Red tests and reproduction

`fixtures/self-verification/check.php` runs the green conformance check and
three intentional failure modes selected by `SELF_VERIFICATION_MUTANT`:

```bash
# Green: exit 0 with the conformance summary above.
php fixtures/self-verification/check.php

# Reversed comparison: the PHP translator result is mutated ≤→≥, <→>.
SELF_VERIFICATION_MUTANT=reversed-comparison php fixtures/self-verification/check.php
# Exit 1; reports Kind: translation, Sample: refund-cap, expected ≤ vs observed ≥.

# Timeout mapped to success: the reporter returns proven for timeout evidence.
SELF_VERIFICATION_MUTANT=timeout-as-proven php fixtures/self-verification/check.php
# Exit 1; reports Kind: reporting, Sample: timeout, Expected: timeout, Observed: proven.

# Skipped required theorem: independent manifest check against a fixture project
# whose Lean module lacks Skipped.required.
SELF_VERIFICATION_MUTANT=skipped-theorem php fixtures/self-verification/check.php
# Exit 1; reports PASS Skipped.present and FAIL Missing required theorem: Skipped.required.
```

`tests/Feature/SelfVerificationTest.php` asserts all three fail with those
diagnostics, and the `php-and-lean` CI job runs the same commands. Both the
conformance cases and the manifest check fail closed rather than reporting
success when evidence is missing or mapped incorrectly.

## Remaining gaps between model and PHP

The proofs are deliberately bounded and do not eliminate the following gaps:

- **PHP translator implementation gap.** Lean proves properties of
  `leanTranslate*` and `reportPolicy`; it does not prove the PHP code of
  `LeanObligationGenerator`, `TheoremVerifier`, `ContractEvidenceReporter` or
  `VerificationOutcomeStatus` matches those models. The conformance runner
  samples actual PHP behavior, which catches concrete regressions (including
  reversed comparisons and timeout-as-proven) but is finite.
- **Fragment gap.** The Lean expression model covers integer literals,
  variables, `+`, `-`, comparisons, Boolean variables, Boolean literals and
  `∧`. It does not cover finite enums, `match` expressions, enum equality,
  negation, or other DSL features accepted by the translator. It also models
  unbounded mathematical `Int`, not PHP's 64-bit overflow/exception behavior
  (which has its separate `Formal.PhpInt` model and differential checks).
- **Rendering gap.** The modeled proposition renderer and sanitization are
  checked against the actual generator on reviewed samples including
  underscore/collision-prone names. It is not a proof of hygiene, precedence or
  formatting for every possible AST and variable name.
- **Reporting abstraction gap.** The policy model assumes evidence fields were
  produced truthfully by a Lean `declare`/build/axiom collector and fresh
  source detection. It models the bounded-search outcome supplied as
  `searchOutcome`; finite sampling exercises the `refuted`, `unknown`,
  `timeout` and `invalid_specification` paths but is not exhaustive. It does not prove the Lean kernel, parser, elaborator,
  `collectAxioms` implementation, process timeout handling, filesystem/cache
  integrity, or that every PHP code path constructs evidence matching the
  model fields. Cache hits, cache keys, report serialization, contradictory
  assumption probes, bounded search completeness and CLI exit codes are outside
  this model.
- **Vacuous assumptions and property semantics.** The translation soundness
  theorem is conditional on the assumption evaluating to `true`; a vacuous
  assumption still makes the implication true. The separate contradiction
  probe and the link from a real PHP method to the modeled arithmetic remain
  outside this self-verification model.
- **Manifest review gap.** The independent job fails if any reviewed required
  theorem is missing, mistyped, non-theorem or uses a disallowed axiom, but the
  reviewed list itself is trusted. Removing a theorem from both the Lean file
  and manifest is a review/process change, not something a theorem checker can
  detect.
