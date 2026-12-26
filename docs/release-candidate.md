# Release candidate: 1.0.0-RC.1

> **Historical note:** this document records the #30 RC.1 candidate and its
> validation. Release preparation for 1.0.0 and its blocked publication/tagging
> decisions are in [release-checklist.md](release-checklist.md); the
> `fixtures/release-candidate/validate.php` script now validates the current
> `1.0.0` candidate (supplied through path-repository `options.versions` and
> dist metadata rather than an explicit `composer.json` version).

Candidate version: **1.0.0-RC.1**
Package: `sanchous98/pest-plugin-formal` (Composer vendor retained by explicit decision)
License: MIT
Repository: [`andreapalladiokiv/pest-plugin-formal`](https://github.com/andreapalladiokiv/pest-plugin-formal), branch `main` (canonical home for code, issues, milestones and pull requests)
Release state: the `1.0.0` candidate is prepared and validated on `main`; no `v1.0.0` tag, GitHub release or registry publication has been performed, and issue #33 was closed prematurely and needs reopening by a maintainer with upstream issue write access

This candidate freezes the supported surface in [api-stability.md](api-stability.md)
and validates the package through real Composer path-repository installs.

## Supported surface and scope decisions

- Stable: Pest DSL (`prove`/property helpers/contracts/`conform`/`counterexample`),
  Lean runner/verifier with explicit axiom policy, refund model/conformance,
  stateful properties, arithmetic model-only safety, versioned reports/CLI,
  optional PHPStan domain-contract rule, content-addressed proof caching.
- Experimental: opt-in Z3 adapter (never required) and the source-extraction /
  translation-boundary prototypes (ADR 0001 **no-go** for automatic PHP source
  translation).
- Deferred: registration/publication to Packagist (#33; this candidate is
  prepared but not published, and #33 was closed prematurely and needs
  reopening), final support policy/manual (#32), general SMT abstraction,
  PHP < 8.4, unpinned Lean, Windows.
- Supported combinations tested: PHP 8.4 and 8.5, Pest 5.4.x, Lean 4.37.1 via
  elan on 64-bit Linux; see [compatibility.md](compatibility.md).

## Validate this candidate

From the package checkout (with PHP 8.4 and Composer available on `PATH`, or
Composer configured through `FORMAL_COMPOSER`/`COMPOSER_BINARY`):

```bash
php fixtures/release-candidate/validate.php
```

The script creates fresh projects under `build/release-candidate/`, installs the
package with a real `composer install` from the path repository pinning
`sanchous98/pest-plugin-formal: 1.0.0-RC.1`, then runs:

1. **Documented quickstart** (`fixtures/quickstart/green`): `vendor/bin/pest`
   runs named Lean proofs, a typed property proof and an ordinary Pest test;
   filtering (`--filter=Demo.cap`), `--parallel`, and the installed
   `vendor/bin/pest-formal verify --manifest=checks.json --json` report are
   checked.
2. **Documented failing example** (`fixtures/quickstart/red`): `vendor/bin/pest`
   must exit non-zero with `Theorem: Demo.unfinished`, disallowed `sorryAx`,
   `Theorem: Broken.failed`, `Broken.lean:4:` and
   `Status: statement_mismatch` in the diagnostics.

The same validation runs in the `release-candidate` CI job and through
`tests/Feature/ReleaseCandidateTest.php`.

## Upgrade steps from 0.x development snapshots

1. Require PHP 8.4 or 8.5, Pest 5.4.x, and the pinned Lean `v4.37.1` through
   elan (`lean-toolchain`).
2. Install the candidate from the path repository or `main` commit:

   ```json
   {
     "require": {
       "php": "^8.4",
       "pestphp/pest": "~5.4.0",
       "sanchous98/pest-plugin-formal": "1.0.0-RC.1"
     },
     "repositories": [
       {
         "type": "path",
         "url": "../pest-plugin-formal",
         "options": {
           "symlink": true,
           "versions": {
             "sanchous98/pest-plugin-formal": "1.0.0-RC.1"
           }
         }
       }
     ],
     "minimum-stability": "RC",
     "prefer-stable": true,
     "config": {"allow-plugins": {"pestphp/pest-plugin": true}}
   }
   ```

   Existing `vendor/bin/pest` and `vendor/bin/pest-formal` usage is unchanged;
   run `composer install`/`composer update sanchous98/pest-plugin-formal`.
3. Delete `.formal-cache/` once if upgrading from an early development build
   (cache envelopes are versioned; stale keys miss automatically, but a clean
   cache gives a deterministic cold/warm baseline).
4. Update CI to consume `vendor/bin/pest-formal verify --manifest=<file> --json`
   and handle exit codes `0` (success), `1` (required failure), `2`
   (usage/config) and `3` (empty selection). See [reports.md](reports.md).
   Pest `prove()` tests still fail with Pest's normal non-zero exit code.
5. Review [api-stability.md](api-stability.md) and [compatibility.md](compatibility.md);
   experimental Z3/source-extraction imports should be treated as opt-in only.
   Automatic PHP source translation remains no-go (ADR 0001).
6. No Composer package publication has occurred; do not point consumers at
   Packagist until #33 is reopened, authorized and completed.

## Outstanding release blockers checklist

- [x] **#34 self-verification** (tracked with #31 / #34 proof-claims audit):
  Lean translation-preservation and reporting-policy proofs, sampled PHP
  conformance, independent clean-build manifest check and red-test mutations
  are documented in [self-verification.md](self-verification.md).
- [x] **#31 proof-claims and trusted-computing-base audit**: every
  success-emitting path traced to evidence, assumptions, axiom dependencies and
  translation limits; adversarial fixtures for vacuous assumptions, mismatched
  declarations, stale artifacts and unsupported syntax added; false positives
  fixed and recorded in [proof-audit.md](proof-audit.md).
- [x] **#32 1.0 manual and support policy**: clean `fixtures/manual` validation
  covers installation, first proof, counterexample replay and conformance;
  published [manual.md](manual.md), [support-policy.md](support-policy.md),
  [troubleshooting.md](troubleshooting.md) and [CONTRIBUTING.md](../CONTRIBUTING.md)
  with metadata/license/ownership review and separate experimental list.
- [ ] **#33 release authorization and distribution (BLOCKED)**: 1.0.0
  preparation, release notes/changelog and path/dist archive validation are in
  [release-checklist.md](release-checklist.md); maintainer authorization,
  owner/visibility/registry credentials and the `v1.0.0` tag/GitHub
  release/publication remain intentionally not performed. GitHub issue #33 was
  closed as completed prematurely without a tag, GitHub release or Packagist
  package; it needs reopening by a maintainer with upstream issue write access.
- [ ] Final review that the 1.0 candidate preserves the stable API and that
  experimental Z3/source-extraction items remain opt-in and clearly labelled.

## Known limitations of the candidate

- Automatic PHP source translation is intentionally deferred/no-go; PHP
  conformance checks compare against executable model scenarios and sampled
  tests, not universally proven source equivalence.
- Lean proofs use unbounded mathematical integers; PHP arithmetic uses the
  documented 8.4 64-bit boundary with separate range/divisor obligations and
  differential checks.
- Self-verification proves properties of modeled translation and reporting, not
  of every PHP implementation path; remaining model/PHP gaps and the exact
  proved properties are stated in [self-verification.md](self-verification.md).
- Lean toolchain versions other than `v4.37.1` and PHP < 8.4 are unsupported.
- Z3 remains optional and opt-in; the main CI job installs pinned Z3 to exercise benchmark/adapter tests, while solver-absent tests and Lean proofs do not depend on it.
