# Refund history example

This is a standalone Pest 5 project that demonstrates history replay,
snapshot restoration, trace shrinking and mutation detection without Lean or
any external service. It installs `pest-plugin-formal` from the path
repository.

```bash
cd examples/refund
composer install --no-interaction --prefer-dist
vendor/bin/pest
```

For repository-level tests that run from the root `vendor/` without installing
this example's dependencies, `replay-history.php` accepts an explicit
`--autoload=<path>` option (for example
`--autoload=../../vendor/autoload.php`). Standalone runs without that option
still require `composer install` in this directory.

Replay a history from disk:

```bash
php replay-history.php --history=histories/duplicate-failing.json --variant=correct
php replay-history.php --history=histories/duplicate-failing.json --variant=duplicate-id
php replay-history.php --history=histories/duplicate-failing.json --variant=counter
php replay-history.php --history=histories/duplicate-failing.json --variant=snapshot
```

The `correct` variant exits 0. Each deliberately mutated variant exits 1 with a
`Divergence reproduced` line and the first split/step disagreement. The Pest
test shrinks the duplicate history to `c1, c3` while keeping `c3`'s dependency
on `c1`, writes it to `build/minimized-duplicate.json` and reproduces the
failure from that saved file.
