# Quickstart

Pest Formal is a Pest 5 plugin for checking named Lean 4 theorems from PHP tests.
The current bootstrap exposes the plugin registration and pinned Lean project;
the `Pest\Formal\prove()` proof API is introduced in the next milestone.

## Requirements

- PHP 8.4
- Composer 2
- Lean 4 through [elan](https://github.com/leanprover/elan). The repository pins
  Lean `v4.37.1` in `lean-toolchain`; run the commands below from the repository
  root so elan selects the pinned toolchain.

## Local development commands

```bash
composer install
lake build Formal
vendor/bin/pest
```

`lake build Formal` compiles the pinned Lean library and its minimal smoke
theorem `Formal.smoke : 2 + 2 = 4`.

## Verify a clean consumer installation

The consumer fixture is a standalone Pest 5 project that installs this package
through a Composer path repository:

```bash
cd tests/Fixtures/consumer
composer install --no-interaction --prefer-dist
vendor/bin/pest
```

The fixture's `vendor/` and `composer.lock` are generated locally and ignored by
git. The smoke test asserts that Composer registered `Pest\Formal\Plugin` in
`vendor/pest-plugins.json` and that Pest loads it.

## Continuous integration

`.github/workflows/ci.yml` runs on a clean Ubuntu runner. It installs PHP 8.4,
Composer and Lean via elan, builds `Formal`, runs the repository Pest suite
(including the Lean smoke test and clean consumer installation test), and runs
the consumer fixture directly.
