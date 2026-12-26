# Release checklist: Pest Formal 1.0.0

## Status: **BLOCKED — DO NOT TAG OR PUBLISH**

Candidate: **1.0.0** (Composer `sanchous98/pest-plugin-formal`, License MIT)  
Branch: `agent/pest-formal-1.0`  
Prepared date: 2026-12-21  
Prepared state: branch pushed to the fork for review; no `v1.0.0` git tag and
no Packagist/registry publication.

This checklist records the release decisions and blockers for #33. Local
preparation and packaging validation are complete for the latest local
review-fix state, while the review branch `agent/pest-formal-1.0` has been
pushed to the fork `Sanchous98/pest-plugin-formal` only at the earlier review
head (the latest local fix commits are unpushed). Tagging and publication are
intentionally stopped at the decision boundary: do not create or push a
`v1.0.0` tag, publish, or announce a registry release until a maintainer has
explicitly authorized each step below.

## Confirmed decisions

| Decision | Value | Evidence / notes |
| --- | --- | --- |
| Package name | `sanchous98/pest-plugin-formal` | `composer.json` `name`, manual/support policy, fixtures |
| Candidate version | `1.0.0` | Supplied through path-repository `options.versions` and dist package metadata; `composer.json` intentionally omits an explicit `version`; [RELEASE_NOTES.md](../RELEASE_NOTES.md) draft; `fixtures/release-1.0/validate.php` pins `1.0.0` |
| License | **MIT** | [LICENSE](../LICENSE) (Copyright (c) 2026 Sanchous98) matches `composer.json` `"license": "MIT"` |
| Package owner / vendor | Composer vendor `sanchous98`; fork `Sanchous98/pest-plugin-formal` (pushed for review); upstream project `andreapalladiokiv/pest-plugin-formal` | `composer.json` support/source links point at the fork and docs name the upstream project explicitly. Registry ownership still requires maintainer confirmation. |
| Visibility | Local/source checkout and fork branch accessible to review workflow; registry visibility not configured | No registry entry exists; maintainer must choose/confirm repository and registry visibility. |
| Distribution / registry | **No publication to Packagist or any registry** | Installation is validated from a path repository and a real `composer archive` dist zip archive only. Registry credentials/authorization are absent. |
| Git tag | **No `v1.0.0` tag created** | Branch `agent/pest-formal-1.0` is pushed to the fork for review; maintainer tag authorization is a separate release blocker and tagging must happen only after final approval. |
| Changelog | `CHANGELOG.md` contains prepared `[1.0.0]` entry plus historical `[1.0.0-RC.1]` | Final maintainer review/date confirmation still required before tag. |
| Release notes | Draft in [RELEASE_NOTES.md](../RELEASE_NOTES.md) with highlights, changes, install/verification steps and known limitations | Not published/announced. |
| Experimental features | Z3 backend and source-extraction/translation boundary are opt-in experimental; automatic PHP source translation is no-go (ADR 0001) | Listed separately in [support-policy.md](support-policy.md) and [api-stability.md](api-stability.md). |

## Prerequisites already completed in this branch

- [x] **#34 self-verification:** Lean reference semantics/translation-preservation
  and proof-reporting policy proofs, sampled PHP conformance, reviewed theorem
  manifest, independent clean CI job and red mutations documented in
  [self-verification.md](self-verification.md).
- [x] **#31 proof-claims/TCB audit:** every success-emitting path traced;
  adversarial fixtures for vacuous assumptions, mismatched declarations, stale
  artifacts and unsupported syntax; false positives fixed in code; isolated CI
  execution documented in [proof-audit.md](proof-audit.md).
- [x] **#32 manual/support policy:** shipping `examples/manual` consumer files
  and clean fixture validation cover installation, first proof, counterexample
  replay and conformance from both path and dist installs; supported versions,
  compatibility, deprecations, troubleshooting, metadata/license/contribution
  review and separate experimental list are in [manual.md](manual.md),
  [support-policy.md](support-policy.md), [troubleshooting.md](troubleshooting.md)
  and [CONTRIBUTING.md](../CONTRIBUTING.md).
- [x] Release-candidate quickstart/failing-example validation
  (`fixtures/release-candidate/validate.php`) updated to validate the current
  `1.0.0` candidate.
- [x] Candidate installation from a path repository and a real `composer
  archive` dist zip archive in clean fixtures, including default-path stable
  API smoke tests (`ArithmeticDifferentialSuite`, `ScenarioExporter`,
  `SelfVerificationExporter`) plus proof, conformance and replay
  (`fixtures/release-1.0/validate.php`).
- [x] Packaging confined with `archive.exclude`/`.gitattributes`; archive
  validation checks required runtime resources, bounded size and absence of
  vendor/build/tests/scratch paths.
- [x] Full local release matrix executed on branch content (see results below);
  no `v1.0.0` tag or publication performed.

## Unresolved blockers (do not bypass)

1. **No publication authorization or tag authorization.** The maintainer has not explicitly
   authorized a 1.0.0 public release or `v1.0.0` tag. The branch is pushed to
   the fork for review, but publishing or tagging remains blocked.
2. **No registry/channel decision and no credentials.** No Packagist/registry
   package entry exists for `sanchous98/pest-plugin-formal`; no account/token
   credentials are configured or committed. The distribution channel (path /
   dist archive only, or later registry) must be explicitly chosen and
   authorized.
3. **Package owner / visibility confirmation.** The Composer vendor is
   `sanchous98`, the review fork is `Sanchous98/pest-plugin-formal` and the
   upstream project is `andreapalladiokiv/pest-plugin-formal`; maintainer must
   confirm registry ownership/visibility alignment before publication.
4. **Tag authorization.** No `v1.0.0` tag may be created until a maintainer
   completes final review and explicitly authorizes the release tag.
5. **Final maintainer review/sign-off.** Audit/manual/support-policy/release
   notes/CI changes require maintainer review. The local environment is PHP
   8.4 only; the remote PHP 8.4/8.5 compatibility matrix and release jobs are
   CI-only.
6. **No remote CI result on the latest fix commit.** The review branch was
   pushed to the fork earlier; the latest local fix commits are not pushed and
   their remote GitHub Actions result has not been observed. CI workflow
   includes proof-audit/manual/release-1.0/Z3 checks and the PHP 8.4/8.5
   matrix, which must be observed green on the reviewed commit before
   tagging/publishing.

## Local validation snapshot (PHP 8.4, post-review-fix local branch)

Recorded during the latest code-review fix pass on branch
`agent/pest-formal-1.0` in this environment (**PHP 8.4 only**). This is a
**point-in-time local snapshot, not a release sign-off**: the branch is pushed
to the fork for review only at the earlier review head, the latest local
review-fix commits are unpushed, `git tag --list v1.0.0` is empty and no
registry publication was performed. Re-run the complete matrix on the final
reviewed/tagged commit before any tag or publication.

- `lake build Formal`: `Build completed successfully (21 jobs).`
- `vendor/bin/pest --colors=never`: `Tests: 289 passed (4401 assertions).`
  Duration 365.64s. Includes Lean tests, self-verification, proof-audit
  adversarials, clean manual fixture path/dist validation, literal manual
  first-proof layout, compatibility fixtures, domain contracts,
  refund/stateful/arithmetic/counterexample tests, toolchain checks, release
  preparation/release-candidate validation and the new example-validator
  tests.
- `composer test:unit` (`--exclude-group=lean`): `Tests: 181 passed
  (3276 assertions).` Duration 38.08s. Verified the non-Lean subset skips
  `lean`-grouped tests and passes.
- `composer validate --strict --no-interaction`: `./composer.json is valid`
  (no warnings; no explicit `version` field; root dev constraint is
  `phpstan/phpstan ^2.4` + `phpstan/phpstan-strict-rules ^2.1`).
- `vendor/bin/phpstan analyse --memory-limit=1G --no-progress` (PHPStan 2.4.0 +
  strict-rules 2.1.3, level 8 over `src`, `bin/pest-formal` and `scripts`):
  `[OK] No errors` (exit `0`).
- `composer validate:examples` and standalone
  `php scripts/verify-examples.php --run --clean` (Composer resolved from
  `FORMAL_COMPOSER`, `COMPOSER_BINARY` or `PATH`): metadata OK for `manual`,
  `refund`, `ledger`, `checkout` and
  `orders`; manual skipped as covered by `validate:manual`; all PASS lines for
  refund (pest + replay variants), ledger (pest, filtered/parallel, PHPStan
  pass/fail fixture, CLI report, replay/mutation), checkout (pest,
  filtered/parallel, replay CLI) and orders (pest, filtered/parallel, scenario
  conformance/mutation); both ended `All selected examples passed.` (exit `0`).
- `php scripts/check-toolchain.php`: `Resolved Pest: v5.4.0 (tested 5.4.x)`,
  `Pinned Lean: leanprover/lean4:v4.37.1 (verified 4.37.1)`.
- `php scripts/verify-self-theorems.php --manifest=lean/self-verification-manifest.json --project=.`:
  `Self-verification manifest check passed: 15 theorem(s) matched reviewed
  names, types and allowed axioms.`
- `php fixtures/self-verification/check.php`: green conformance
  `4/4 translation samples, 9/9 assignment samples, 17/17 reporting samples
  matched`. Red mutations all exited `1` with the expected diagnostics:
  `reversed-comparison` (`Kind: translation`, `Sample: refund-cap`),
  `timeout-as-proven` (`Kind: reporting`, `Sample: timeout`,
  `Expected: timeout`, `Observed: proven`) and `skipped-theorem`
  (`Missing required theorem: Skipped.required`).
- `php fixtures/proof-audit/audit.php`:
  `Proof audit adversarial fixtures passed: vacuous assumptions, mismatched
  declarations, stale artifacts and unsupported syntax fail closed.`
- `php fixtures/manual/validate.php`: both path repository and dist archive
  clean fixtures printed `1.0 manual clean fixture validated for 1.0.0
  (...): installation, first proof, counterexample replay and conformance
  passed.`
- `php fixtures/release-1.0/validate.php`: path repository and real
  `composer archive` dist archive installs in clean fixtures passed proof,
  conformance, replay and default-path stable API smoke tests; installed dist
  `scripts/verify-examples.php` and `composer validate:examples` both reported
  `repository-only validation skipped for installed distribution` cleanly
  (exit `0`); archive was about 1.3 MB (checked bounds and required runtime
  entries; repository-only examples/vendor/build/tests/scratch excluded);
  fixture printed final archive size/SHA-256 and `Release 1.0.0 candidate
  validated from path repository and real composer dist archive in clean
  fixtures.` (Archive size/hash change when docs are edited: re-run before tag.)
- `php fixtures/release-candidate/validate.php` behavior is covered by the full
  Pest suite's release-candidate validation test (not separately invoked in
  this snapshot).
- `php fixtures/php-semantics/differential.php`: `324 cases, 324 matched,
  0 discrepancies`.
- `php fixtures/smt/benchmark.php`: with pinned Z3 4.13.4 reported `available:
  true` and exercised unsat/sat/contradictory/timeout cases with `isProof:
  false`; with `FORMAL_Z3_BINARY=/nonexistent/pest-formal/z3` reported
  `available: false`, `cases: []` without claiming proof.
- Domain PHPStan fixtures: passing config `[OK] No errors` (exit `0`); invalid
  config exited `1` with `file_errors: 5` including stale enum case
  `Currency::JPY`, `Unknown field minorUnit`, `incompatible_operands`,
  `unknown_variable $missing` and `empty_match`.
- Tag/publication check: `git tag --list v1.0.0` is empty; branch
  `agent/pest-formal-1.0` is pushed to the fork for review at the earlier
  review head, while the latest local review-fix commits are unpushed; no tag
  or registry publication was performed.
- **Not run locally:** PHP 8.5 compatibility matrix and remote GitHub Actions
  jobs (`self-verification-independent`, compatibility matrix, release-1-0,
  Z3-enabled main job, etc.). They are defined in `.github/workflows/ci.yml`
  and must be observed green on the reviewed commit before tagging/publishing.

## Maintainer instructions (ONLY after explicit authorization)

These are instructions for a future authorized release. **Do not execute them
as part of this preparation.**

1. Review the branch diff (`agent/pest-formal-1.0` vs `main`),
   [proof-audit.md](proof-audit.md), [manual.md](manual.md),
   [support-policy.md](support-policy.md), [RELEASE_NOTES.md](../RELEASE_NOTES.md),
   `CHANGELOG.md` and CI workflow; arrange review-branch update for any later
   local fix commits.
2. Confirm package owner/visibility/license (`MIT`), registry/channel decision
   and credentials out-of-band. Never commit tokens/credentials.
3. On a clean checkout of the approved commit (with Lean 4.37.1 via elan,
   PHP 8.4/8.5, Composer 2, and pinned Z3 4.13.4 for the full SMT checks):
   ```bash
   composer validate --strict
   composer install --no-interaction --prefer-dist
   composer test:unit
   lake build Formal
   vendor/bin/pest --colors=never
   php scripts/check-toolchain.php
   php fixtures/proof-audit/audit.php
   php fixtures/manual/validate.php
   php fixtures/release-candidate/validate.php
   php fixtures/release-1.0/validate.php
   php scripts/verify-self-theorems.php --manifest=lean/self-verification-manifest.json --project=.
   ```
   Confirm all exit `0`; confirm `git tag --list v1.0.0` is still empty.
4. Confirm `CHANGELOG.md` `[1.0.0]` date/entries and `RELEASE_NOTES.md` are
   final; verify no uncommitted changes remain. If any file changes, create a
   reviewed change and rerun the matrix before tagging.
5. Only after written authorization, create and push the signed/annotated tag:
   ```bash
   git tag -a v1.0.0 -m "Pest Formal 1.0.0"
   git push origin v1.0.0
   ```
6. Only after written authorization for the chosen registry (for example a
   Packagist account owning vendor `sanchous98`), publish through that
   registry's approved mechanism using out-of-band credentials. There is no
   `composer publish` command; follow the registry's normal package submission/
   webhook process and verify the package entry metadata (name, MIT license,
   version `1.0.0`, source/dist URLs).
7. After publication, verify the exact released version from the approved
   registry in a clean project (not path/dist):
   ```bash
   composer require sanchous98/pest-plugin-formal:1.0.0
   # run the documented proof + conformance smoke checks
   ```
   Record the registry install result, release notes publication, tag/commit
   SHA and any checksums; update this checklist status only then.

Until every blocker above is cleared and explicit authorization is recorded,
the release status remains **BLOCKED** and no tag or publication occurs.
