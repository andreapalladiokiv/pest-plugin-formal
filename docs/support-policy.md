# Support policy and package governance

This document publishes the 1.0 support policy, compatibility commitment,
deprecation process, metadata/license decisions, contribution policy and the
separate experimental-feature list required by #32. API classification is in
[api-stability.md](api-stability.md); installation and usage are in
[manual.md](manual.md).

## Supported versions

Only combinations exercised by the repository tests and CI are supported:

| Component | Supported range | Tested in CI/fixtures | Notes |
| --- | --- | --- | --- |
| PHP | `^8.4` — PHP 8.4 and 8.5 | PHP 8.4 and 8.5 on 64-bit Linux/POSIX | PHP < 8.4 is unsupported; code uses typed class constants, strict types and PHP 8.4 semantics |
| Pest | `^5.4` | Pest 5.4.x and 5.5.x with bundled ParaTest `--parallel` | Below Pest 5.4 is unsupported and later 5.x releases install but are untested; plugin registration uses `extra.pest.plugins` |
| Lean | Pinned `leanprover/lean4:v4.37.1` via elan | Lean 4.37.1 via elan | Toolchain is pinned by `lean-toolchain`; arbitrary/unpinned Lean versions are unsupported and may change diagnostics or proof behavior |
| OS / target | Linux/POSIX, 64-bit PHP integer target | Ubuntu CI runners and Debian bookworm PHP containers | Process-group cleanup, paths with spaces and POSIX tooling are used; Windows is unsupported |
| Composer | Composer 2 | Composer 2 (`preferred-install: dist`) | Path-repository installs are supported for candidate validation |
| PHPStan | Repository dev analysis: `phpstan/phpstan ^2.4` with `phpstan/phpstan-strict-rules ^2.1` (level 8 strict rules); consumer optional integration: PHPStan 2.x (`^2.1` in fixtures, tested with 2.4.x) | Root PHPStan level 8 strict-rules CI job and domain-contract rule jobs | Never auto-registered for consumers; optional integration failure does not affect core proofs |
| Z3 | Optional pinned 4.13.4 | Opt-in only; main CI job installs pinned Z3 and runs benchmark/adapter tests | Experimental adapter; not a Composer requirement, and solver-absent tests/Lean proofs remain independent; see experimental list below |

Unsupported combinations (PHP < 8.4, Pest below 5.4, unpinned Lean, Windows, Z3 as
a required dependency, automatic PHP source translation) must fail closed or be
rejected, not approximated. The compatibility matrix in
[compatibility.md](compatibility.md) and `.github/workflows/ci.yml` is the
authoritative tested set.

## Backward compatibility

- **Stable API.** Public classes/functions marked `@api` in the `Pest\Formal\*`
  namespace keep their documented signatures and semantics throughout 1.x.
  Backward-compatible additions (new optional parameters at the end, new
  methods/classes, new report fields with compatible defaults) may appear in
  minor releases. Removing or incompatibly changing a stable API requires a
  major (2.0) release.
- **CLI and exit codes.** `bin/pest-formal` commands, options and stable exit
  codes (`0` success/refuted, `1` verification/replay failure, `2` usage/config
  error, `3` empty selection) are stable for 1.x.
- **Versioned formats.** JSON report (`pest-formal-report` v1), check manifest
  (`pest-formal-checks` v1), witness (`pest-formal-witness` v1), scenario fixture
  (`pest-formal-refund-scenarios` v1), cache artifact payload versioning and
  self-verification manifest v1 are versioned. Readers reject unknown major
  versions instead of guessing; compatible fields may be added within a
  version, while incompatible changes require a new major schema version.
  `VerificationOutcomeStatus` includes the non-proof `specification_consistent`
  status; report parsing accepts it only for model evidence with `passed =
  false` and rejects a passing forged variant.
- **Internal model-only evidence.** `ContractEvidenceReporter::propertyProof()`
  is `@internal` for self-verification reporting-policy conformance only.
  Typed-property and other model-only evidence cannot make a `ContractReport`
  successful on their own; `ContractReport::isSuccessful()` requires at least
  one successful method-contract evidence item and `assertPassed()` fails
  closed.
- **Lean theorem/scenario inputs.** Checked theorem names, expected types,
  allowed axioms and scenario formats are versioned inputs. Changing a
  reviewed theorem type or manifest entry is a reviewed change, not a silent
  cache-compatible edit.
- **Experimental APIs.** May change or disappear in minor releases without a
  deprecation cycle and always carry an explicit experimental/non-proof status.
  They are never required for a passing CI run.

## Deprecation policy

- Deprecating a stable API requires a documented notice in `CHANGELOG.md` and
  the relevant docs, plus a runtime deprecation signal where practical (for
  example `trigger_error(..., E_USER_DEPRECATED)` or a documented warning).
- A deprecated stable API remains functional for at least the next minor
  release and is removed only in the next major release, unless a security or
  correctness issue requires an immediate fail-closed change (documented in
  the changelog).
- Versioned JSON schemas are not silently mutated: a breaking field/meaning
  change requires a new major schema version and reader rejection of the old
  major; `pest-formal-report` v1 stays readable across 1.x.
- Experimental items are exempt from the deprecation guarantee but any removal
  or behavior change is recorded in `CHANGELOG.md`.

## Package metadata, license and ownership review

Decisions for the 1.0 package:

- **Package name:** `sanchous98/pest-plugin-formal` (Composer `name`).
- **License:** **MIT**, matching the repository `LICENSE` file (Copyright (c)
  2026 Sanchous98) and `composer.json` `"license": "MIT"`. Contributions are
  accepted under the same MIT terms.
- **Composer metadata:** PHP `^8.4`, `nikic/php-parser ^5.6`,
  `pestphp/pest ^5.4`, `pestphp/pest-plugin ^5.0`,
  `symfony/process ^8.2`; consumer optional integration targets PHPStan 2.x and
  repository dev analysis uses `phpstan/phpstan ^2.4` with
  `phpstan/phpstan-strict-rules ^2.1`; plugin entry
  `Pest\Formal\Plugin`; binary `bin/pest-formal`; PSR-4 `Pest\Formal\` → `src/`.
  `homepage`, `support.source` and `support.issues` point to the canonical
  repository `andreapalladiokiv/pest-plugin-formal` on `main`, and
  `support.docs` points to its permanent `tree/main/docs` URL; metadata is
  validated by the manual fixture and release checks.
- **Source repository / owner:** the canonical home repository is
  [`andreapalladiokiv/pest-plugin-formal`](https://github.com/andreapalladiokiv/pest-plugin-formal)
  (`main` branch hosts code, issues, milestones and pull requests). The
  Composer package/vendor remains `sanchous98/pest-plugin-formal` by explicit
  decision and is not silently renamed (license Copyright (c) 2026
  Sanchous98). Maintainer registry ownership alignment, publication
  authorization and credentials are **not yet confirmed** and block #33
  publication/tagging. GitHub issue #33 was closed as completed prematurely:
  no `v1.0.0` tag, GitHub release or Packagist package exists, so #33 needs
  reopening by a maintainer with upstream issue write access; see
  [release-checklist.md](release-checklist.md).
- **Visibility / distribution:** source and release preparation live on the
  public `main` branch of the canonical repository; registry visibility is not
  configured. The `1.0.0` candidate is supplied through path-repository
  `options.versions` and dist package metadata (the root `composer.json`
  intentionally omits an explicit `version`) and is validated from path and
  real `composer archive` dist archive installs. Packagist/registry
  publication is **not performed** and no `v1.0.0` tag or GitHub release is
  created; see [release-checklist.md](release-checklist.md).

## Experimental features (listed separately)

These are opt-in prototypes, excluded from stable compatibility promises and
never required for Lean proofs (the main CI job installs pinned Z3 to exercise
the optional benchmark/adapter tests; solver-absent paths are tested too):

1. **Z3 counterexample backend** — `Pest\Formal\Smt\*`,
   `Counterexample\Z3CounterexampleSearch`, optional pinned Z3 4.13.4
   (ADR 0002). Search results are `refuted`/`unknown`/`timeout`/`unsupported`;
   `unsat` never becomes `proven`.
2. **PHP source extraction / translation boundary** — `Pest\Formal\Source\*`
   extractors and model-adaptation prototypes. Automatic PHP source translation
   is **no-go** for 1.0 (ADR 0001); extracted obligations are always
   experimental/non-proof evidence and never produce successful proof claims.

Stable features are listed in [manual.md](manual.md#6-feature-status-stable-experimental-and-deferred)
and classified with reasons in [api-stability.md](api-stability.md).

## Contribution and security policy

- Contributions are welcome for issues with satisfied dependencies; follow
  [CONTRIBUTING.md](../CONTRIBUTING.md). New proof rules require a passing
  property and a closely related failing property; conformance fixes require a
  seed or minimal replayable history with expected/observed outcomes.
- Changes must keep strict PHP 8.4 typing, tests, docs, changelog and CI
  relevant; experimental features must remain opt-in and never required by CI.
- Do not commit secrets, credentials, registry tokens or tag/publish from
  contributor branches. Maintainers review and perform any authorized
  publication/tagging per [release-checklist.md](release-checklist.md).
- Report security-sensitive issues privately to the maintainers rather than in
  a public issue with exploit details; include a minimal reproduction and
  affected versions.

## Support boundaries and known limitations

Support covers documented stable behavior on the matrix above and
troubleshooting in [troubleshooting.md](troubleshooting.md). It does not cover:
Lean kernel/toolchain defects, PHP runtime/OS defects, untrusted Lean projects
or PHP callables (those are executed by design; run untrusted code in isolated
CI without secrets), automatic PHP source translation (no-go), method result
models for result-call postconditions or model-only contract evidence presented as
a PHP method proof (both unsupported in 1.0 and fail closed), typed-property
`propertyProof()` as public API (internal to self-verification reporting-policy
conformance and unable to make a `ContractReport` successful on its own), Z3 completeness
or external solver behavior, Windows, or unbounded resource consumption outside
documented timeouts/budgets. See [proof-audit.md](proof-audit.md) for the
trusted computing base and remaining model/PHP gaps.
