# Pest Formal 1.0.0 — release notes (DRAFT, NOT TAGGED OR PUBLISHED)

> **Release status: BLOCKED for tagging and publication.** This is the 1.0.0
> release-note draft for maintainer approval on `main` in the
> canonical repository [`andreapalladiokiv/pest-plugin-formal`](https://github.com/andreapalladiokiv/pest-plugin-formal).
> The Composer package/vendor remains `sanchous98/pest-plugin-formal` by
> explicit decision. No `v1.0.0` git tag, GitHub release and
> no Packagist or any other registry publication has been performed; GitHub
> issue #33 was closed prematurely and needs reopening by a maintainer with
> upstream issue write access. See [docs/release-checklist.md](docs/release-checklist.md) for the
> unresolved authorization, owner/visibility/registry and credentials decisions
> and the maintainer-only instructions that must be completed first.

## Highlights

Pest Formal 1.0.0 is a Pest 5 plugin for checking mathematical properties with
Lean 4 and comparing PHP implementations against executable specifications. It
keeps universal Lean proofs, sampled PHP checks, scenario conformance and
counterexample search visibly separate, and fails closed on missing,
mismatched, stale, timed-out or disallowed-axiom evidence.

- **Typed property DSL and named Lean proofs:** `prove()` supports named Lean
  theorems (with `expect()` statement matching) and typed properties
  (`forAll`/`assuming`/`that`) compiled to deterministic hygienic Lean
  obligations with `omega`, explicit axiom policies (default `propext`,
  `Classical.choice`, `Quot.sound`; `sorryAx` always rejected) and bounded
  process timeouts.
- **Contracts and domain validation:** Pest/attribute method contracts,
  source-mapped evidence reporting, explicit immutable value-object mappings,
  domain contract validation (Pest + optional PHPStan rule) while automatic PHP
  source translation remains **no-go** (ADR 0001).
- **Counterexamples and witnesses:** versioned portable witness format v1,
  independent declared-semantics replay, minimization, Pest `counterexample()`
  helper and `bin/pest-formal replay|minimize` (opt-in pinned Z3 adapter remains
  experimental and never produces proofs).
- **Refund/stateful/arithmetic models:** executable refund model, deterministic
  scenarios, independent PHP conformance adapter, stateful base/preservation
  obligations and bounded exploration, replay/snapshot equivalence, history
  shrinking, PHP 8.4 arithmetic outcome model, range/divisor safety
  obligations and 324-case differential suite.
- **Versioned CI reports and CLI:** `pest-formal-report` v1,
  `pest-formal-checks` v1, replay hints and stable exit codes `0`/`1`/`2`/`3`.
- **Content-addressed proof cache:** keyed by source/imports, toolchain,
  options and axiom policy; atomic writes, locking and parallel-worker
  isolation; cached verdicts are revalidated against the current request,
  theorem invariants and policy.
- **Audited trusted computing base (#31):** every success-emitting path traced
  to evidence, assumptions, axiom dependencies and translation limits in
  [docs/proof-audit.md](docs/proof-audit.md), with adversarial fixtures for
  vacuous assumptions, mismatched declarations, stale artifacts and unsupported
  syntax, plus resolved false-positive findings.
- **1.0 manual and support policy (#32):** installation, first proof,
  counterexample replay, conformance, reports, support matrix,
  backward-compatibility/deprecation policy, troubleshooting and contribution
  policy in [docs/manual.md](docs/manual.md),
  [docs/support-policy.md](docs/support-policy.md),
  [docs/troubleshooting.md](docs/troubleshooting.md) and
  [CONTRIBUTING.md](CONTRIBUTING.md).
- **Self-verification (#34):** independent Lean reference semantics and
  structural-induction translation-preservation proofs, sound proof-reporting
  policy model, separate sampled PHP conformance, reviewed independent Lean
  manifest check in a clean CI job, and red mutations for reversed comparisons,
  timeout-as-proven and skipped required theorems
  ([docs/self-verification.md](docs/self-verification.md)).

## Changes since 1.0.0-RC.1

- Attribute-free constructor bound search (#68): for classes/constructors
  without `#[Invariant]`/`#[Requires]`, `checkContract()` searches both ends
  of each integer field's accepted range by deterministic halving between an
  accepted baseline and a refused value with other fields held accepted, then
  checks the last accepted and first refused values and the accepted-value
  neighbours. Starting from `PHP_INT_MAX`/`PHP_INT_MIN` halving takes about 63
  constructor calls per end (bounded at 64 per end and 128 per field plus
  bounded anchor checks) and depends only on the seed; `details.boundSearch`
  records calls and boundaries. The fallback finds only the edges of one
  continuous range (a constructor accepting only even numbers needs an
  attribute); bounds stated by `#[Invariant]` or constructor `#[Requires]` are
  used as they are without a search. The #66 Discount example without
  `#[Invariant]` fails `checkContract()` for every seed 0..19.
- Class invariants and constructor contracts (#66, #67): repeatable
  `#[Invariant]` class attributes with parent/trait inheritance and
  domain/PHPStan validation; `checkContract()` generates receiver, parameter
  and nested objects satisfying invariants, checks returned objects and mutable
  receivers after calls, and checks `checkContract(Class::class,
  '__construct')` acceptance/refusal at invariant bounds. Constructor
  `#[Requires]`/`#[Ensures]` are supported, constrain generated objects built
  through the constructor, allow constructor `Ensures` to read fields as
  after-construction state, refuse constructor calls in conditions and `$this`
  in constructor `Requires`, and print visible notes when factory-built objects
  bypass constructor attributes or the parameter-to-field mapping is unknown.
  `#[Invariant]` checks nothing in a running application; constructors keep
  their own runtime checks.
- Receiver, `self` and `static` contracts (#64): `$this->field` reads mapped or
  reflected class properties including private fields (`Ensures` only for
  `readonly` fields; non-readonly is refused with the ambiguous before/after
  reason until Remember/Later), enum methods use `$this` as the enum case with
  `self::Case` and exhaustive `match ($this)`, static methods refuse `$this`,
  `self`/`static` constants (int/bool/enum only; other types refused by name)
  and types work, `static::CONSTANT` is limited to final classes/constants or
  enums, and trait contracts resolve `$this`/`self`/`static` as the class using
  the trait. `checkContract()` generates and shows the receiver object/enum
  case, builds mapped receivers through constructor/factory mappings, discards
  and counts receiver construction refusals and shrinks receiver fields as part
  of the input; `contract()` closures pass the receiver through a declared
  `receiver()`/`withReceiver()` parameter (direct `$this` refused) with the
  same fingerprint as attributes; `modelProof()` refuses receiver conditions
  as `unsupported_receiver_in_condition`. Discovery, domain validation/PHPStan,
  diagnostics, documentation and tests updated.
- Removed development-machine paths from the package, tests, fixtures and
  documentation: the pre-freeze `Z3Solver::DEFAULT_BINARY` constant was
  removed, Z3 is resolved only via the constructor argument,
  `FORMAL_Z3_BINARY` or `PATH`, and tests/fixtures resolve Composer via
  `FORMAL_COMPOSER`, `COMPOSER_BINARY` or `PATH` (#53).
- Completed the proof-claims/TCB audit and fixed false-positive findings:
  malformed/mismatched verification results can no longer become `proven`
  contract evidence; `VerificationResult::isVerified()` enforces matching
  theorem evidence; stale/copied cache artifacts are rejected and recomputed;
  unsupported property syntax is classified `invalid_specification`; empty or
  partial conformance counts no longer report success. Method-contract model
  evidence now reports at most `specification_consistent` (never method
  `proven` or a passing verdict), result-dependent postconditions fail closed
  because explicit result models are unsupported in 1.0, and typed property
  proof evidence uses internal `propertyProof()` (#41, #47). Contract
  postconditions now name the returned value by calling the contract method
  with its own parameters in order using PHP notation (for example `$this->sub($a, $b) === $a - $b`, or `self::sub($a, $b)` for a static method);
  `$result` is no longer reserved and Pest closures take the result as their
  first parameter under any unused name. `Ensures` may also call the method
  with other arguments, which run again as sampled PHP calls, report every
  call's arguments/result, discard inputs whose call arguments violate
  `Requires`, and are refused by `modelProof()` (no Lean translation).
  Added `checkContract()`: a registered Pest test over deterministic seeded
  inputs meeting `Requires` for `int`, `bool`, enum and explicitly mapped
  value-object parameters/results (strict enum case validation; nested value
  objects, constructor/factory and accessor-method mappings, constructor/
  factory-refused discarded inputs counted/shown, recursive field-wise
  shrinking, modelProof fail-closed for value-object conditions), with
  user-added inputs (mapped objects or field arrays),
  seed configuration, minimized failing inputs via `WitnessMinimizer`, clear
  failures for exceptions/wrong result types/too few inputs/missing `Ensures`,
  condition source locations and explicit "test, not proof" sampled evidence
  (`checkContract()` counts as `sampled_php_check` in `ContractReport`). Limits:
  methods must be side-effect free because they are called many times; a contract
  repeating the body repeats its mistakes; conditions simpler than the code find
  more; proving the body remains out of scope (ADR 0001) (#62, #63).
  Constant literal multiplication (`$this->fee($x) * 100 <= $x * 5`) is supported
  consistently across parser, semantics, domain contracts, sampled checks and
  Lean `omega`, while variable-times-variable products are rejected
  fail-closed.
- Fixed the README quickstart `prove('Formal.smoke')` example to pass the
  repository root containing `lean-toolchain` and `lakefile.toml`
  (`->in(__DIR__.'/..')` from `tests/`), with a real Lean regression test
  guarding the documented path/module/statement (#43).
- Published the 1.0 manual, support policy, troubleshooting guide and
  contribution policy; shipped a self-contained `examples/manual` consumer
  project used by the manual fixture and dist smoke tests.
- Added the self-verification model proofs, conformance API, independent Lean
  manifest checker and red-test mutation coverage.
- Prepared the `1.0.0` candidate without an explicit `composer.json` version
  (path-repository `options.versions` and dist metadata supply `1.0.0`) and
  rewrote `fixtures/release-1.0/validate.php` to build and install the real
  `composer archive` dist zip with default-path runtime resource smoke tests.

## Install and verify

Requirements: PHP 8.4/8.5 on 64-bit Linux/POSIX, Composer 2, Pest 5.4.x or 5.5.x, and
Lean 4.37.1 through elan (`leanprover/lean4:v4.37.1`, pinned by
`lean-toolchain`). See [docs/manual.md](docs/manual.md) and
[docs/support-policy.md](docs/support-policy.md).

### Candidate install from a local checkout / path repository (available now)

```json
{
  "require": {
    "php": "^8.4",
    "pestphp/pest": "~5.4.0",
    "sanchous98/pest-plugin-formal": "1.0.0"
  },
  "repositories": [
    {
      "type": "path",
      "url": "../pest-plugin-formal",
      "options": {
        "symlink": true,
        "versions": {"sanchous98/pest-plugin-formal": "1.0.0"}
      }
    }
  ],
  "minimum-stability": "stable",
  "prefer-stable": true,
  "config": {
    "allow-plugins": {"pestphp/pest-plugin": true}
  }
}
```

```bash
composer install --no-interaction --prefer-dist
vendor/bin/pest --colors=never
```

Verify the exact candidate from both a path repository and a real
`composer archive` dist zip archive in fresh Composer projects (proof,
conformance, replay and default-path stable API smoke tests):

```bash
php fixtures/release-1.0/validate.php
```

Verify the manual clean fixture, proof audit and repository suite:

```bash
php fixtures/manual/validate.php
php fixtures/proof-audit/audit.php
lake build Formal
vendor/bin/pest --colors=never
```

### Registry install (NOT YET AVAILABLE — blocked)

No registry publication has occurred. After maintainer authorization and
publication to the approved registry (see
[docs/release-checklist.md](docs/release-checklist.md)), the install command is
expected to be:

```bash
composer require sanchous98/pest-plugin-formal:1.0.0
```

Do not document or advertise a registry install until the checklist blockers
are cleared and the exact published `1.0.0` package has been verified from that
registry in a clean project.

## Verification matrix

The supported/tested matrix is PHP 8.4 and 8.5, Pest 5.4.x and 5.5.x, Lean 4.37.1 via
elan on 64-bit Linux/POSIX; consumer optional PHPStan 2.x (tested 2.4.x; the
repository dev toolchain uses `phpstan/phpstan ^2.4` with
`phpstan/phpstan-strict-rules ^2.1` at level 8) and pinned Z3 4.13.4 are not
required; the main CI job also installs pinned Z3 4.13.4 to exercise the
opt-in benchmark/adapter tests. A point-in-time local validation run on `main`
on PHP 8.4 (not a release sign-off; re-run on the final approved commit before
any tag/publication) passed the full Pest suite (`320 passed`, `4713
assertions`), the non-Lean subset via `composer test:unit` (`192 passed`,
`3378 assertions`), `composer validate --strict`, PHPStan level 8 with strict
rules (`[OK] No errors`, PHPStan 2.4.0 + strict-rules 2.1.3),
`composer validate:examples` and the standalone example validator
(all examples passed), the toolchain assertion (`Pest v5.4.0` and `Lean
4.37.1`), `lake build Formal`, the independent self-verification Lean check
(`15 theorem(s)`), self-verification red mutations, proof-audit adversarial
script, manual clean fixture (path and dist channels), release-1.0 path
repository and real composer dist archive validation (proof, conformance,
replay, default-path stable API smoke tests, and clean installed-dist
repository-only `validate:examples` skip; archive about 1.3 MB), arithmetic
differential suite (`324/324`), pinned Z3 benchmark and solver-absent
behavior, and domain PHPStan passing/invalid fixtures. PHP 8.5 plus the remote
GitHub Actions matrix remain CI-only entries and must be observed green on
the final `main` commit. Detailed snapshot results and blockers are recorded
in [docs/release-checklist.md](docs/release-checklist.md).

## Known limitations

- **Automatic PHP source translation is no-go** (ADR 0001); source extraction
  prototypes are experimental and never proof evidence. Use the typed DSL or
  explicit model adapters.
- **Lean proofs are universal only over the declared typed model** and trusted
  pinned Lean toolchain; they do not prove PHP method bodies. Method-contract
  model evidence is at most `specification_consistent` and never method
  `proven`; explicit result models for result-call postconditions are
  unsupported in 1.0 and fail closed. Contradiction probing is limited to its supported
  tactic fragment; vacuous/unsupported forms fail closed rather than silently
  approximating.
- **Sampled PHP checks and scenario conformance are finite evidence**, not
  universal proofs, and are reported separately from Lean proof verdicts.
- **Model/PHP gaps** in self-verification remain documented in
  [docs/self-verification.md](docs/self-verification.md) (finite sampling,
  fragment/render coverage, reporting abstraction, vacuous-assumption
  semantics, trusted manifest review).
- **Method-source freshness** for model proofs requires `currentSource`; without
  it freshness is the caller's assertion. The proof cache is trusted local
  storage (corruption/request validation, not malicious-writer protection).
- **Unsupported environments:** PHP < 8.4, Pest below 5.4, unpinned/arbitrary Lean
  toolchains, Windows/non-POSIX, Z3 as a required dependency. Z3 is experimental
  and opt-in; general SMT abstraction is deferred.
- **Distribution blockers:** no Packagist/registry publication, no `v1.0.0`
  tag, no credentials/authorization and no final maintainer sign-off yet.

## License, ownership and publication

License: **MIT** (see [LICENSE](LICENSE); Copyright (c) 2026 Sanchous98).
Composer package name/vendor (retained by explicit decision):
`sanchous98/pest-plugin-formal`. Canonical source repository and home:
[`andreapalladiokiv/pest-plugin-formal`](https://github.com/andreapalladiokiv/pest-plugin-formal)
(`main` branch). The 1.0.0 candidate and release preparation live on `main`,
but no `v1.0.0` git tag, GitHub release or registry publication exists;
`v1.0.0` tagging, publication authorization, registry alignment and
credentials remain unresolved blockers, and GitHub issue #33 was closed
prematurely and needs reopening. This draft is not an announcement of a
published release.
