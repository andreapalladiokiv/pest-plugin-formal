# Quickstart

Pest Formal is a Pest 5 plugin for checking named Lean 4 theorems from PHP tests.
The Lean runner is independent of Pest; the Pest API registers one normal Pest
test per named proof.

## Requirements

- PHP 8.4
- Composer 2
- Pest `^5.4` (5.4.x and 5.5.x are tested)
- Lean 4 through [elan](https://github.com/leanprover/elan). The repository pins
  Lean `v4.37.1` in `lean-toolchain`; run commands from the project directory so
  elan selects the pinned toolchain.

## Verify a named Lean theorem

In a Pest test file (the standalone fixture `fixtures/quickstart/green` has
`lean/Demo.lean` next to this test):

```php
<?php

declare(strict_types=1);

use function Pest\Formal\prove;

prove('Demo.cap')
    ->in(__DIR__.'/../lean')
    ->expect('2 + 2 = 4')
    ->timeout(120);
```

`prove()` registers a Pest test named `Lean proof Demo.cap`.

- `in()` selects the directory containing `lakefile.toml` and `lean-toolchain`.
- The declaration must be fully qualified. The module defaults to the prefix
  before the final dot (`Demo` for `Demo.cap`); use `->module('Demo.Basic')` when
  the theorem is imported from another module or the module name differs.
- `expect()` is optional. When supplied, Lean elaborates the proposition and
  checks it definitionally against the theorem's type. The proposition is
  elaborated in the root namespace with no extra namespaces opened by the
  checker: unqualified names resolve to root-level declarations exported by the
  checked module or its imports (so a user type named `Expr` is `Expr`, not
  `Lean.Expr`), and declarations inside a namespace must be qualified (for
  example `MyNamespace.Expr` or `Lean.Expr`). `open` directives in the checked
  module are not applied. A term that cannot be elaborated (syntax error,
  unknown or ambiguous name, placeholder/metavariable, or a non-`Prop` type) is
  reported as `invalid_statement`, never as a process failure.
- `timeout()` is optional and defaults to 120 seconds per Lean process.
- `prove('Demo.cap', '2 + 2 = 4')` is shorthand for the expected proposition.

The verifier rejects missing declarations, non-theorems, direct or indirect
`sorry`, custom axioms not on the allowlist, and mismatched statements. See
[docs/axioms.md](axioms.md) for the explicit axiom policy.

## Local development commands

From the repository root:

```bash
composer install
lake build Formal
vendor/bin/pest
composer analyse
composer format
composer lint
```

`lake build Formal` compiles the pinned Lean library and smoke theorem
`Formal.smoke : 2 + 2 = 4`. Static analysis runs PHPStan level 8 with strict
rules from root `phpstan.neon` (`phpstan/phpstan ^2.4` +
`phpstan/phpstan-strict-rules ^2.1`) over `src`, `bin/pest-formal` and
`scripts`; it does not require Lean or a built `.lake` directory. Code style
uses Laravel Pint (`laravel/pint ^1.33`) with the `per` (PER Coding Style)
preset in `pint.json`; `composer format` applies it and `composer lint` checks
it (including `bin/pest-formal`). Generated `vendor`, `build`, `.lake`,
`.formal-cache` and `.phpunit.cache` directories are excluded, while PHP
examples and fixtures are formatted too; the intentional same-line closure
declaration in `tests/Feature/SymbolicParserTest.php` uses a file-local
`@php-cs-fixer-ignore no_multiple_statements_per_line` annotation. Proof verification results are cached under
`.formal-cache/`; see [caching.md](caching.md) for cache keys, incomplete-input
bypass, cancellation and parallel-worker isolation.

## Green quickstart fixture

`fixtures/quickstart/green` is a standalone Pest 5 project that installs this
package through a Composer path repository and runs named proofs plus an
ordinary Pest test:

```bash
cd fixtures/quickstart/green
composer install --no-interaction --prefer-dist
vendor/bin/pest
```

It exits `0` and prints `Lean proof Demo.cap`, `Lean proof Demo.addZero`, and
the ordinary test.

Pest's standard filtering also selects proofs or ordinary tests because each
proof is a normal test whose name contains the theorem:

```bash
vendor/bin/pest --filter=Demo.cap
vendor/bin/pest --filter="ordinary Pest tests"
```

## Red quickstart fixture

`fixtures/quickstart/red` demonstrates failure reporting. It contains a
verified proof, a `sorry` proof, a missing declaration, a statement mismatch,
and an elaboration failure:

```bash
cd fixtures/quickstart/red
composer install --no-interaction --prefer-dist
vendor/bin/pest
```

Expect exit code `1`. The output lists every rejected proof with its theorem
name, verification status, and diagnostics (including source locations such as
`Broken.lean:4:`). An ordinary Pest test in the same file still passes. Every
proof registered with `prove()` is required, so a full run returns a failing
exit code if any selected proof is unverified; `--filter` runs only the selected
subset.

## Clean consumer installation fixture

`fixtures/consumer` is a minimal Pest 5 project that installs this package from
the path repository and checks that Composer registered `Pest\Formal\Plugin` in
`vendor/pest-plugins.json`:

```bash
cd fixtures/consumer
composer install --no-interaction --prefer-dist
vendor/bin/pest
```

Generated `vendor/`, `composer.lock`, and Lean `.lake/` directories are ignored
by git in every fixture.

## Continuous integration

`.github/workflows/ci.yml` runs on a clean Ubuntu runner. It installs PHP 8.4,
Composer and Lean via elan, then:

- builds `Formal` and runs the repository Pest suite (including the Lean smoke
  test and clean consumer installation test);
- installs and runs the clean consumer fixture directly;
- installs and runs the green quickstart fixture expecting exit code `0`;
- installs and runs the red quickstart fixture expecting a failing exit code and
  checks the reported theorem diagnostics;
- runs the `refund-conformance` job against `fixtures/refund`: the correct
  independent PHP implementation must pass with separate conformance counts,
  while the injected off-by-one and declined-refund accounting variants must
  fail with seed, step, expected, observed and replay-command diagnostics;
- runs the `integer-differential` job: the real PHP arithmetic model must match
  all 324 boundary cases, while injected rounding and bound mutants must fail
  and leave replayable discrepancy files for the native probe.
- runs the `release-candidate` job: installs the current `1.0.0` candidate
  from the path repository into fresh Composer projects and runs the documented
  quickstart and failing example; see [release-candidate.md](release-candidate.md).
- runs the `release-1-0` job: builds the real `composer archive` dist zip and
  validates path and dist installs with proof, conformance, replay and
  default-path stable API smoke tests, plus the manual validation script.
- runs the `compatibility-matrix` job on PHP 8.4 and 8.5 with Pest 5.4.x
  (`~5.4.0`, verified resolved 5.4.x) and pinned Lean 4.37.1: clean consumer
  fixtures run normally, filtered and with `--parallel`, plus the installed CLI
  JSON verification report; see [compatibility.md](compatibility.md) and
  [reports.md](reports.md).
- runs the `examples` job: clean path-repository installs of `examples/refund`,
  `examples/ledger`, `examples/checkout` and `examples/orders`, Pest suites
  including real Lean proofs, the ledger PHPStan pass/fail fixtures, CLI report
  and counterexample replays, and mutation detection; see the [examples
  index](../README.md#examples).
- runs the `static-analysis` job on PHP 8.4: validates Composer metadata,
  runs PHPStan level 8 with strict rules (`composer analyse`), and enforces
  Laravel Pint's PER style check (`composer lint`) over the PHP sources and
  `bin/pest-formal`.
- installs pinned Z3 4.13.4 in the main PHP 8.4 job and runs the opt-in SMT
  benchmark/adapter tests alongside solver-absent behavior tests.
- runs the `workflow-lint` job: verifies the GitHub Actions workflow with
  pinned `actionlint` 1.7.7 (release tarball pinned by SHA-256) so invalid YAML
  or job IDs fail before merge. To run the same check locally:

```bash
mkdir -p build/actionlint
curl -sSfL -o build/actionlint/actionlint.tar.gz \
  https://github.com/rhysd/actionlint/releases/download/v1.7.7/actionlint_1.7.7_linux_amd64.tar.gz
echo "023070a287cd8cccd71515fedc843f1985bf96c436b7effaecce67290e7e0757  build/actionlint/actionlint.tar.gz" | sha256sum -c -
tar -xzf build/actionlint/actionlint.tar.gz -C build/actionlint actionlint
build/actionlint/actionlint .github/workflows/ci.yml
```

The workflow sets top-level `permissions: contents: read`, gives every job an
explicit `timeout-minutes`, and pins third-party actions to full commit SHAs
with version comments (`actions/checkout` v4.4.0 and
`shivammathur/setup-php` v2). Lean jobs use the shared
`.github/actions/setup-elan` composite action, which downloads pinned elan
4.5.0 from its GitHub release, verifies its SHA-256 checksum, adds
`$HOME/.elan/bin` to `PATH`, and installs the toolchain pinned by
`lean-toolchain` (`leanprover/lean4:v4.37.1`).

Both `push` and `pull_request` run all CI jobs. Repository `main` should be
protected to require the CI check names. Only a repository administrator can
configure branch protection; run
`scripts/configure-main-branch-protection.sh` with an admin `gh` token (it
refuses to apply anything when the token lacks `admin` permission). The
required-check list must stay in sync with the workflow job names.
