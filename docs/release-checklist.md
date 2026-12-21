# Release checklist: Pest Formal 1.0.0

## Status: **BLOCKED — DO NOT TAG OR PUBLISH**

Candidate: **1.0.0** (Composer `sanchous98/pest-plugin-formal`, License MIT)  
Branch: `agent/pest-formal-1.0`  
Prepared date: 2026-12-21  
Prepared state: no push, no `v1.0.0` git tag, no Packagist/registry publication.

This checklist records the release decisions and blockers for #33. All local
preparation is complete, but publication/tagging is intentionally stopped at
the decision boundary. Treat this document as an explicit block: do not tag,
push a tag, publish, or announce a registry release until a maintainer has
explicitly authorized each step below.

## Confirmed decisions

| Decision | Value | Evidence / notes |
| --- | --- | --- |
| Package name | `sanchous98/pest-plugin-formal` | `composer.json` `name`, manual/support policy, fixtures |
| Candidate version | `1.0.0` | `composer.json` `version`; [RELEASE_NOTES.md](../RELEASE_NOTES.md) draft; `fixtures/release-1.0/validate.php` pins `1.0.0` |
| License | **MIT** | [LICENSE](../LICENSE) (Copyright (c) 2026 Sanchous98) matches `composer.json` `"license": "MIT"` |
| Package owner / vendor | Composer vendor `sanchous98`; upstream GitHub repository `andreapalladiokiv/pest-plugin-formal` | Name/links in `composer.json` and docs. Maintainer ownership/registry alignment still requires explicit confirmation. |
| Visibility | Local/source checkout accessible to development workflow; registry visibility not configured | No registry entry exists; maintainer must choose/confirm repository and registry visibility. |
| Distribution / registry | **No publication to Packagist or any registry** in this preparation | Installation is validated from a path repository and local dist zip archive only. Registry credentials/authorization are absent. |
| Git tag | **No `v1.0.0` tag created** (and no push) | Maintainer tag authorization is a release blocker; tagging must happen only after final approval. |
| Changelog | `CHANGELOG.md` contains prepared `[1.0.0]` entry plus historical `[1.0.0-RC.1]` | Final maintainer review/date confirmation still required before tag. |
| Release notes | Draft in [RELEASE_NOTES.md](../RELEASE_NOTES.md) with highlights, changes, install/verification steps and known limitations | Not published/announced. |
| Experimental features | Z3 backend and source-extraction/translation boundary are opt-in experimental; automatic PHP source translation is no-go (ADR 0001) | Listed separately in [support-policy.md](support-policy.md) and [api-stability.md](api-stability.md). |

## Prerequisites already completed in this branch

- [x] **#34 self-verification:** Lean reference semantics/translation-preservation
  and reporting-policy proofs, sampled PHP conformance, reviewed theorem
  manifest, independent clean CI job and red mutations documented in
  [self-verification.md](self-verification.md).
- [x] **#31 proof-claims/TCB audit:** every success-emitting path traced;
  adversarial fixtures for vacuous assumptions, mismatched declarations, stale
  artifacts and unsupported syntax; false positives fixed in code; isolated CI
  execution documented in [proof-audit.md](proof-audit.md).
- [x] **#32 manual/support policy:** clean fixture validates installation, first
  proof, counterexample replay and conformance; supported versions,
  compatibility, deprecations, troubleshooting, metadata/license/contribution
  review and separate experimental list in [manual.md](manual.md),
  [support-policy.md](support-policy.md), [troubleshooting.md](troubleshooting.md)
  and [CONTRIBUTING.md](../CONTRIBUTING.md).
- [x] Release-candidate quickstart/failing-example validation
  (`fixtures/release-candidate/validate.php`) updated to validate the current
  `1.0.0` candidate.
- [x] Candidate installation from path repository and local dist zip archive in
  clean fixtures with proof, conformance and counterexample smoke tests
  (`fixtures/release-1.0/validate.php`).
- [x] Full local release matrix executed on branch content (see results below);
  no `v1.0.0` tag or publication performed.

## Unresolved blockers (do not bypass)

1. **No publication authorization.** The maintainer has not explicitly
   authorized a 1.0.0 public release, tagging, push or registry publication.
2. **No registry/channel decision and no credentials.** No Packagist/registry
   package entry exists for `sanchous98/pest-plugin-formal`; no account/token
   credentials are configured or committed. The distribution channel (path /
   dist archive only, or later registry) must be explicitly chosen and
   authorized.
3. **Package owner / visibility confirmation.** The Composer vendor is
   `sanchous98`, while the upstream repository is
   `andreapalladiokiv/pest-plugin-formal`; maintainer must confirm ownership,
   repository visibility, support URL and registry ownership alignment.
4. **Tag authorization.** No `v1.0.0` tag may be created until a maintainer
   completes final review and explicitly authorizes the release tag/push.
5. **Final maintainer review/sign-off.** Audit/manual/support-policy/release
   notes/CI changes require maintainer review. The local environment is PHP
   8.4 only; the remote PHP 8.4/8.5 compatibility matrix and release-1.0 CI job
   have not run on the final commit because no push is authorized.
6. **No remote CI result on final commit.** CI workflow includes
   `proof-audit`/manual/release-1.0 steps and the PHP 8.4/8.5 matrix, but they
   can only be observed after an authorized push / PR.

## Final local release matrix results (PHP 8.4, prepared branch)

Recorded on the final preparation commit in this environment (PHP 8.4 only;
no tag, push or publication follows):

- `lake build Formal`: `Build completed successfully (21 jobs).`
- `vendor/bin/pest --colors=never`: `Tests: 224 passed (3404 assertions).`
  Includes Lean tests, self-verification, proof-audit adversarials, clean
  manual fixture, compatibility fixtures, domain contracts, refund/stateful/
  arithmetic/counterexample tests and release preparation/release-candidate
  validation.
- `php scripts/verify-self-theorems.php --manifest=lean/self-verification-manifest.json --project=.`:
  `Self-verification manifest check passed: 15 theorem(s) matched reviewed
  names, types and allowed axioms.`
- `php fixtures/self-verification/check.php`: green conformance
  `4/4 translation samples, 9/9 assignment samples, 11/11 reporting samples
  matched`. Red mutations all exited `1` with the expected diagnostics:
  `reversed-comparison` (`Kind: translation`, `Sample: refund-cap`),
  `timeout-as-proven` (`Expected: timeout`, `Observed: proven`) and
  `skipped-theorem` (`Missing required theorem: Skipped.required`).
- `php fixtures/proof-audit/audit.php`:
  `Proof audit adversarial fixtures passed: vacuous assumptions, mismatched
  declarations, stale artifacts and unsupported syntax fail closed.`
- `php fixtures/manual/validate.php`:
  `1.0 manual clean fixture validated for 1.0.0: installation, first proof,
  counterexample replay and conformance passed.`
- `php fixtures/release-candidate/validate.php`:
  `Release candidate 1.0.0 validated in fresh Composer projects.` Quickstart
  normal/filtered/parallel/CLI report and failing example diagnostics passed.
- `php fixtures/release-1.0/validate.php`: path repository and local dist zip
  archive installs in clean fixtures passed proof, conformance and
  counterexample smoke tests; script printed the dist archive SHA-256 and
  `Release 1.0.0 candidate validated from path repository and dist archive in
  clean fixtures.`
- `php fixtures/php-semantics/differential.php`: `324 cases, 324 matched,
  0 discrepancies`.
- `examples/refund/replay-history.php --history=histories/duplicate-failing.json --variant=correct`:
  `History equivalence: live, replay and snapshot restoration agree at 4
  generated split point(s) 0..3`, `No divergence`.
- Domain PHPStan fixtures: passing config `[OK] No errors`; invalid config
  exits `1` with the expected `Unknown field minorUnit`, unknown enum case and
  incompatible operand diagnostics.
- Tag/publication check: `git tag --list v1.0.0` is empty and no `git push`
  was performed.
- **Not run locally (blocked on push/CI authorization):** PHP 8.5
  compatibility matrix and remote GitHub Actions jobs (`self-verification-independent`,
  compatibility matrix, release-1.0, etc.). They are defined in
  `.github/workflows/ci.yml` and must be observed green in CI after an
  authorized push/PR before tagging/publishing.

## Maintainer instructions (ONLY after explicit authorization)

These are instructions for a future authorized release. **Do not execute them
as part of this preparation.**

1. Review `git diff 9f942a7..HEAD` (or branch diff), [proof-audit.md](proof-audit.md),
   [manual.md](manual.md), [support-policy.md](support-policy.md),
   [RELEASE_NOTES.md](../RELEASE_NOTES.md), `CHANGELOG.md` and CI workflow.
2. Confirm package owner/visibility/license (`MIT`), registry/channel decision
   and credentials out-of-band. Never commit tokens/credentials.
3. On a clean checkout of the approved commit (with Lean 4.37.1 via elan,
   PHP 8.4/8.5, Composer 2):
   ```bash
   lake build Formal
   vendor/bin/pest --colors=never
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
   git push origin agent/pest-formal-1.0
   git push origin v1.0.0
   ```
6. Only after written authorization for the chosen registry (for example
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
