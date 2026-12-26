# Contributing to Pest Formal

Pest Formal is developed as a Pest 5 plugin that verifies Lean 4 proofs and
checks PHP conformance against executable specifications. Contributions are
accepted under the repository's [MIT license](LICENSE).

## Contribution policy

- Pick an issue whose dependencies are satisfied; keep changes scoped to the
  issue and preserve existing behavior/tests.
- Never commit to `main` directly or push release tags without maintainer
  authorization. Work on a topic branch and keep commits small and reviewable.
- Do not include secrets, registry credentials, or publication/tagging actions.
  Release preparation is documented in
  [docs/release-checklist.md](docs/release-checklist.md) and remains blocked
  until maintainer authorization.
- Experimental features (Z3, source extraction/translation boundary) must stay
  opt-in, clearly labelled experimental/non-proof, and never required for a
  passing CI run. Automatic PHP source translation is no-go for 1.0 (ADR 0001).
- Update documentation, `CHANGELOG.md` and CI/tests with behavior changes.

## Development requirements

- PHP 8.4 (strict types; PHP 8.4 and 8.5 are tested) with Composer 2.
- Workflow `.github/workflows/ci.yml` changes must pass pinned `actionlint`
  1.7.7; see the `workflow-lint` job and local command in
  [docs/quickstart.md](docs/quickstart.md#continuous-integration).
- Pest 5.4.x dependencies installed with `composer install` (the package allows
  `^5.4`; CI also runs the clean fixtures on Pest 5.5.x).
- Lean 4.37.1 installed through elan (`lean-toolchain` pins
  `leanprover/lean4:v4.37.1`). Run Lean commands from the repository root.
- PHPStan 2.4.x (`phpstan/phpstan:^2.4`) with
  `phpstan/phpstan-strict-rules:^2.1` (`composer analyse`, configured in root
  `phpstan.neon` at level 8 over `src`, `bin/pest-formal` and `scripts`; no
  Lean needed). Consumers opting into the optional domain-contract rule use
  PHPStan 2.x (`^2.1` in example fixtures, tested with 2.4.x). Optional pinned
  Z3 4.13.4 is never required.
- Laravel Pint 1.33.x (`laravel/pint:^1.33`) with the `per` (PER Coding Style)
  preset in `pint.json` (`composer format` applies formatting, `composer lint`
  checks it; both also cover the extensionless `bin/pest-formal`). Generated
  directories (`vendor`, `build`, `.lake`, `.formal-cache`, `.phpunit.cache`)
  are excluded; PHP examples and fixtures are formatted too. The intentional
  same-line closure declaration in `tests/Feature/SymbolicParserTest.php` keeps
  `no_multiple_statements_per_line` disabled file-locally with
  `@php-cs-fixer-ignore` so its ambiguity diagnostic remains covered.

```bash
composer install --no-interaction --prefer-dist
lake build Formal
vendor/bin/pest --colors=never
vendor/bin/pest --colors=never --exclude-group=lean   # fast non-Lean subset
composer analyse
composer lint
```

Adversarial proof-audit fixtures and the clean manual fixture can be run
directly:

```bash
php fixtures/proof-audit/audit.php
php fixtures/manual/validate.php
```

## What to include in a change

- **New proof rule/property:** include a property that must pass and a closely
  related property that must fail (proof failure, contradiction, mismatch or
  disallowed axiom). Keep assertions and diagnostics source-mapped; prove the
  behavior with real Lean, not mocks of Lean output.
- **Conformance/counterexample fix:** include the seed or minimal replayable
  input/history, expected model outcome, observed PHP outcome and a replay
  command/test. Conformance counts and sampled checks must remain separate from
  Lean proofs.
- **Evidence/reporting change:** keep evidence kinds distinct, preserve
  versioned schemas/exit codes, and fail closed on malformed/mismatched/stale
  evidence. Update `docs/proof-audit.md` when a success path or trusted
  component changes.
- **CI/performance-sensitive changes:** keep tests deterministic and add
  caching/timeout coverage where relevant; no test may require network access
  at run time beyond Composer dependency installation in fixtures.
- **Docs/manual changes:** run the manual fixture validation script and check
  that documented commands actually execute.

## Code style and review

- Use `declare(strict_types=1);`, typed properties/parameters/returns and
  existing namespaces/patterns; public stable APIs carry `@api` and internal
  helpers `@internal`.
- Keep PHP 8.4 compatibility (no 8.5-only syntax in runtime code).
- Prefer explicit failure and diagnostics over silent fallbacks; never weaken a
  property or upgrade sampled/experimental evidence to a proof.
- Format PHP with `composer format` and keep `composer lint` clean alongside
  `composer analyse` and the relevant Pest tests before opening a change;
  maintainers run the full suite and release matrix before merging/publishing.

## Reporting issues and security

Include the failing command/output, versions (PHP/Composer/Pest/Lean),
`lean-toolchain`, and minimal files or replay commands. Report
security-sensitive issues privately to the maintainers with a minimal
reproduction and affected versions rather than posting exploit details in a
public issue.
