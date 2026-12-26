# Supported versions and compatibility fixtures

## Supported and tested matrix

The release candidate supports only the combinations exercised by tests and CI:

| Component | Supported | Tested |
| --- | --- | --- |
| PHP | `^8.4` (PHP 8.4 and 8.5) | PHP 8.4.x and PHP 8.5.x |
| Pest | `^5.4` | Pest 5.4.x and 5.5.x, with the bundled ParaTest parallel runner |
| Lean | pinned `leanprover/lean4:v4.37.1` from `lean-toolchain` | Lean 4.37.1 via elan |
| OS/runtime | Linux/POSIX, 64-bit PHP target | Ubuntu CI runners and PHP 8.4/8.5 bookworm containers |
| Z3 | optional, not required | opt-in only; never required by CI |

Combinations exercised in the `compatibility-matrix` CI job:

- PHP 8.4 + Pest 5.4 + Lean 4.37.1: clean consumer fixture (normal, filtered,
  `--parallel`), quickstart green fixture (normal, filtered, cold-cache
  `--parallel`, installed CLI JSON report) and quickstart red fixture failure.
- PHP 8.5 + Pest 5.4 + Lean 4.37.1: same clean fixtures and runs.
- PHP 8.4 and 8.5 + Pest 5.5 + Lean 4.37.1 (`compatibility-pest-5-5` job): the
  consumer and quickstart fixtures, normally and with `--parallel`.
- PHP 8.4 full repository suite (including Lean tests, cache concurrency,
  report/CLI tests, contract evidence, conformance and release-candidate tests)
  remains the `php-and-lean` CI job.

Not supported or not tested for 1.0: PHP < 8.4, Pest outside 5.4.x and 5.5.x, arbitrary unpinned
Lean toolchains, Windows process handling, Z3 as a required dependency and
automatic PHP source translation (deferred/no-go, ADR 0001). Report unsupported
combinations as unsupported; do not approximate them.

## Clean consumer fixtures

- `fixtures/consumer`: minimal Pest 5 project installed from the path
  repository; checks Composer plugin registration and documented functions.
- `fixtures/quickstart/green`: named theorem proofs, typed property proof,
  ordinary Pest test, `checks.json` CLI manifest, filtered and parallel runs.
- `fixtures/quickstart/red`: failing proofs for diagnostics/exit-code checks.
- `fixtures/counterexample`: witness replay CLI and Pest helper.
- `fixtures/refund`: PHP scenario conformance variants.
- `examples/refund`: standalone history replay/shrinking example.
- `examples/ledger`, `examples/checkout`, `examples/orders`: repository-only
  realistic examples (value objects/contracts/PHPStan, arithmetic safety/
  counterexamples, enum FSM/conformance/stateful) validated from clean installs
  by repository-only `scripts/verify-examples.php` / `composer validate:examples`
  and the CI `examples` job; installed dist packages skip that validator cleanly.

- `fixtures/manual`: self-contained 1.0 manual clean fixture (installation,
  first proof, typed property, counterexample replay and conformance); validate
  with `php fixtures/manual/validate.php`.

All fixtures install with real Composer commands; generated `vendor/`,
`composer.lock`, `.lake/`, `.formal-cache/` and build outputs are gitignored.
The supported-version matrix, deprecation and compatibility commitments are in
[support-policy.md](support-policy.md).

Local commands (requires `php` and `composer` on `PATH`):

```bash
cd fixtures/consumer
composer install --no-interaction --prefer-dist
vendor/bin/pest
vendor/bin/pest --filter='documented Pest Formal functions'
vendor/bin/pest --parallel

cd ../quickstart/green
composer install --no-interaction --prefer-dist
vendor/bin/pest
vendor/bin/pest --filter=Demo.cap
rm -rf .formal-cache
vendor/bin/pest --parallel
vendor/bin/pest-formal verify --manifest=checks.json --json
```
