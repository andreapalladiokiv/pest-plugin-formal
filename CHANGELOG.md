# Changelog

All notable changes to `sanchous98/pest-plugin-formal` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and versions follow semantic versioning.

## [Unreleased]

Tagging and publication remain **BLOCKED** pending maintainer authorization (see
[docs/release-checklist.md](docs/release-checklist.md)).

### Fixed

- Boolean property obligations now use sound propositional simplification before
  `omega`, so Boolean tautologies prove and literal/Boolean contradictions reach
  the contradiction probe instead of failing as `proof_failed`.
- Self-verification reporting now preserves the requested declaration and
  proposition, rejects complete evidence for an unrelated property request,
  models bounded-search `refuted`/`timeout`/unknown outcomes truthfully, and
  aligns Lean fixture name sanitization for underscore/collision-prone bindings.
- Empty finite enum domains are rejected as invalid specifications instead of
  vacuously yielding `contradictory_assumptions`.

## [1.0.0] - 2026-12-21 (prepared; NOT TAGGED OR PUBLISHED)

First stable 1.0 release candidate prepared and verified locally. No `v1.0.0`
git tag or registry/Packagist publication has been performed; release
authorization, ownership/visibility/registry and credentials remain blockers
recorded in [docs/release-checklist.md](docs/release-checklist.md). This entry
includes the cumulative 1.0.0-RC.1 surface below plus:

### Added

- 1.0 manual and support policy (#32): published `docs/manual.md`,
  `docs/support-policy.md`, `docs/troubleshooting.md` and `CONTRIBUTING.md`;
  reviewed MIT license/package metadata and listed experimental features
  separately; added clean `fixtures/manual` validation covering installation,
  first proof, counterexample replay and conformance, run by
  `tests/Feature/ManualFixtureTest.php` and CI.
- Proof-claims and trusted-computing-base audit (#31): documented every
  success-emitting path, its evidence, assumptions, axiom dependencies and
  translation limits in [docs/proof-audit.md](docs/proof-audit.md), added
  adversarial fixtures/tests for vacuous assumptions, mismatched declarations,
  stale artifacts and unsupported syntax, and recorded #34 self-verification
  and isolated CI check results.
- Self-verification (#34): independent Lean reference semantics for the
  supported integer/Boolean expression fragment, structural-induction
  translation-preservation proofs (including assumptions and implication), a
  sound proof-reporting policy model, sampled PHP conformance through the
  `Pest\Formal\SelfVerification` API, red-test mutations for reversed
  comparisons, timeout-as-proven and skipped required theorems, and an
  independent CI manifest check with pinned Lean in a clean build
  ([docs/self-verification.md](docs/self-verification.md)).
- Release preparation (#33): draft [RELEASE_NOTES.md](RELEASE_NOTES.md),
  [docs/release-checklist.md](docs/release-checklist.md) with explicit BLOCKED
  status, Composer version `1.0.0`, and `fixtures/release-1.0/validate.php`
  verifying the candidate from a path repository and local dist zip archive in
  clean fixtures with proof, conformance and counterexample smoke tests.

### Fixed

- Contract evidence reporting no longer reports `proven` for malformed or
  mismatched verification results; `VerificationResult::isVerified()` now
  requires matching theorem evidence; cached proof artifacts are validated
  against the current request and axiom policy; unsupported property syntax is
  classified as `invalid_specification` in reports; empty/partial conformance
  counts no longer report success.

### Changed

- Composer package metadata now identifies version `1.0.0`, package
  `sanchous98/pest-plugin-formal`, MIT license and support/source links; the
  release-candidate validation script validates the current `composer.json`
  version.
- `RELEASE_NOTES.md`, `docs/release-checklist.md` and this changelog record the
  release decisions and unresolved blockers without creating a tag or
  publishing.

### Deferred / Known limitations

- Automatic PHP source translation is **no-go** for 1.0 (ADR 0001); source
  extraction remains experimental and never produces proof evidence.
- Z3 support is opt-in experimental and never required by Composer or CI.
- Packagist/registry publication and `v1.0.0` tagging are **BLOCKED** pending
  maintainer authorization, owner/visibility/registry decision and credentials
  ([docs/release-checklist.md](docs/release-checklist.md)).
- Self-verification model/PHP gaps and trusted-computing-base limits are
  documented in [docs/self-verification.md](docs/self-verification.md) and
  [docs/proof-audit.md](docs/proof-audit.md).

## [1.0.0-RC.1] - 2026-12-21

First release candidate freezing the 1.0 public surface. Not yet published to
Packagist; validate from the path repository as described in
[docs/release-candidate.md](docs/release-candidate.md).

### Added

- Typed property DSL (`prove()->forAll()->assuming()->that()`), deterministic
  hygienic Lean obligations, contradictory-assumption detection and explicit
  axiom policy enforcement.
- Bounded Lean process runner with paths-with-spaces support, timeouts and
  process-group cleanup; governance source locations and diagnostics.
- Content-addressed proof cache keyed by source, transitive imports, toolchain,
  options and axiom policy, with checksummed atomic writes, per-key locking,
  cancellation recovery and project-scoped parallel-worker isolation
  ([docs/caching.md](docs/caching.md)).
- Versioned JSON verification report (`pest-formal-report` v1), check manifest
  (`pest-formal-checks` v1), replay hints, required/optional check policy and
  stable CLI exit codes `0`/`1`/`2`/`3` ([docs/reports.md](docs/reports.md)).
- Clean PHP 8.4/8.5 + Pest 5.4 + Lean 4.37.1 compatibility fixture matrix,
  including filtered and `--parallel` runs ([docs/compatibility.md](docs/compatibility.md)).
- Refund executable model, deterministic scenarios, replayable conformance
  checks, stateful command/event/obligation helpers, snapshot/optimized replay
  equivalence, history shrinking and standalone `examples/refund`.
- Contract declarations/attributes, source-mapped evidence reporting (model
  proofs, experimental translated evidence, sampled PHP checks), immutable
  value-object mappings, domain contract validation and optional PHPStan rule.
- Counterexample search/minimization/replay, versioned witness format v1 and
  opt-in pinned Z3 adapter (experimental).
- PHP 8.4 arithmetic outcome model, range/valid-divisor safety obligations and
  deterministic boundary differential suite with replayable discrepancies.
- Public API stability classification ([docs/api-stability.md](docs/api-stability.md))
  and release-candidate validation script/fixture.

### Changed

- Composer package metadata now identifies version `1.0.0-RC.1`, package
  `sanchous98/pest-plugin-formal` and MIT license while remaining installable
  through path repositories.
- Proof verification results include optional cache key / cache-hit metadata;
  existing `describe()` output and verification semantics are preserved.
- CLI `verify` uses ECS-style stable text headings and versioned JSON output;
  `replay`/`minimize` keep their previous behavior and share documented exit
  codes.

### Deferred / Known limitations

- Automatic PHP source translation is **no-go** for 1.0 (ADR 0001); source
  extraction remains experimental and never produces proof evidence.
- Z3 support is opt-in experimental and never required by Composer or CI.
- Packagist publication is deferred to #33; proof-audit/support-policy items
  #31/#32 remain release blockers listed in
  [docs/release-candidate.md](docs/release-candidate.md); #34
  self-verification is documented in [docs/self-verification.md](docs/self-verification.md).
