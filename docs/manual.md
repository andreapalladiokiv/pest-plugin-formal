# Pest Formal 1.0 manual

Pest Formal is a Pest 5 plugin for checking mathematical properties with Lean 4
and comparing PHP implementations against executable specifications. This
manual is the adopter guide for the 1.0 surface. The supported API is frozen in
[api-stability.md](api-stability.md); version support, compatibility and
deprecation commitments are in [support-policy.md](support-policy.md), and
diagnostic guidance is in [troubleshooting.md](troubleshooting.md).

> **Distribution status.** The 1.0 candidate is validated from the source
> checkout through a Composer path repository. No Packagist/registry
> publication or `v1.0.0` git tag has been performed yet; see
> [release-checklist.md](release-checklist.md) for the blocked release
> decisions and maintainer instructions.

## 1. Requirements and installation

Requirements:

- PHP 8.4 or 8.5 on 64-bit Linux/POSIX (PHP 8.4 is the primary development
  target);
- Composer 2;
- Pest 5.4.x;
- Lean 4.37.1 installed through [elan](https://github.com/leanprover/elan).
  The package and fixtures pin `leanprover/lean4:v4.37.1` in `lean-toolchain`;
  run commands from the project root so elan selects the pinned toolchain.
- Optional only: PHPStan 2.1 for the domain-contract rule, and pinned Z3 4.13.4
  for the experimental opt-in adapter. Neither is required for proofs or CI.

Install the 1.0 candidate from a local checkout with a Composer path repository.
The package name is `sanchous98/pest-plugin-formal` and the license is MIT.

```json
{
  "require": {
    "php": "^8.4",
    "pestphp/pest": "^5.4",
    "sanchous98/pest-plugin-formal": "1.0.0"
  },
  "repositories": [
    {
      "type": "path",
      "url": "../pest-plugin-formal",
      "options": {"symlink": true}
    }
  ],
  "minimum-stability": "dev",
  "prefer-stable": true,
  "config": {
    "allow-plugins": {"pestphp/pest-plugin": true}
  }
}
```

The prepared candidate version is `1.0.0` in this repository's `composer.json`;
before tagging/publication, install it from the path repository or a local
dist archive pinned to `1.0.0`. After a future authorized publication, use the
approved registry with the same exact `1.0.0` version constraint. The release
is currently **BLOCKED** pending maintainer authorization; see
[release-checklist.md](release-checklist.md).

```bash
composer install --no-interaction --prefer-dist
vendor/bin/pest --version
```

Composer registers `Pest\Formal\Plugin` through the package's `extra.pest`
metadata. Confirm installation by checking that `vendor/pest-plugins.json`
contains the plugin class and that `vendor/bin/pest-formal` exists. A working
end-to-end installation is also exercised by the clean manual fixture below.

## 2. First proof

Create a small Lean project in your repository, for example `lean/`:

```lean
-- lean/Manual.lean
namespace Manual

theorem cap : 2 + 2 = 4 := by
  omega

end Manual
```

`lean/lakefile.toml`:

```toml
name = "manual"
version = "0.1.0"
defaultTargets = ["Manual"]

[[lean_lib]]
name = "Manual"
srcDir = "lean"
```

and `lean/lean-toolchain` containing the pinned toolchain
`leanprover/lean4:v4.37.1`.

From a Pest test, prove the named theorem:

```php
<?php

declare(strict_types=1);

use function Pest\Formal\prove;

prove('Manual.cap')
    ->in(__DIR__.'/../lean')
    ->expect('2 + 2 = 4')
    ->timeout(120);
```

Run it:

```bash
vendor/bin/pest
```

`prove()` registers a normal Pest test named `Lean proof Manual.cap`. The
verifier runs `lake build Manual`, inspects the exact declaration, checks it is
a theorem, compares its type with the expected proposition when supplied, and
collects transitive axioms. It accepts only the standard axiom allowlist
(`propext`, `Classical.choice`, `Quot.sound`) by default; `sorryAx` is always
rejected. Missing declarations, non-theorems, elaboration failures, statement
mismatches, timeouts and disallowed axioms fail the test with the theorem name,
status and source diagnostics. See [axioms.md](axioms.md) and
[quickstart.md](quickstart.md).

You can also prove a universally quantified property over the typed DSL:

```php
use function Pest\Formal\integer;
use function Pest\Formal\prove;

prove('non-negative stays non-negative')
    ->forAll(x: integer())
    ->assuming(
        fn ($x) =>
            $x >= 0
    )
    ->that(
        fn ($x) =>
            $x >= 0
    );
```

The closures are parsed symbolically from their source file and never executed;
place each closure on its own line. The supported fragment uses unbounded
mathematical integers, Booleans, finite enums with exhaustive `match`, and
operators `+`, `-`, `<`, `<=`, `>`, `>=`, `===`, `!==`, `&&`. Calls, mutations,
casts, loose comparisons, strings/floats and other unsupported constructs are
rejected with a `file:line:column` diagnostic. See
[properties.md](properties.md) and [expressions.md](expressions.md).

A contradictory assumption is reported as `contradictory_assumptions` rather
than a useful verified property when Lean's contradiction probe proves the
assumptions unsatisfiable.

## 3. Counterexample replay

Witnesses use a portable, versioned JSON format (`pest-formal-witness` v1) that
records the property fingerprint, typed bindings, semantics identity and
assignments. Replay independently rechecks the witness against the declared
unbounded-integer semantics, optionally checks a PHP predicate, minimizes
within a budget, and prints a reproducible replay command.

`fixtures/manual/counterexample/property.php` defines a property, and
`witness.json` contains a witness that violates it:

```php
use Pest\Formal\Counterexample\MinimizationBudget;
use Pest\Formal\Witness\Witness;

use function Pest\Formal\counterexample;

$property = require __DIR__.'/../counterexample/property.php';
$witness = Witness::fromJson(
    (string) file_get_contents(__DIR__.'/../counterexample/witness.json'),
    $property,
);
$phpPredicate = require __DIR__.'/../counterexample/predicate.php';

counterexample(
    'manual off-by-one witness',
    $property,
    $witness,
    $phpPredicate,
    new MinimizationBudget(200),
);
```

The test passes only when the fresh witness replays as `refuted` (the
assumptions hold and the conclusion is false in the declared semantics). The
same flow is available from the installed CLI:

```bash
vendor/bin/pest-formal replay \
  --spec=counterexample/property.php \
  --witness=counterexample/witness.json \
  --php=counterexample/predicate.php \
  --budget=200
```

The CLI prints `Status: refuted`, the minimized witness, model replay details,
the PHP predicate result and a `Replay:` command. Exit code `0` confirms a
valid refutation; `1` means stale/invalid/divergent/non-refuting input; `2` is
a usage or file error. Stale witnesses (for example after editing the property)
are rejected rather than accepted against the wrong property. See
[replay.md](replay.md), [witnesses.md](witnesses.md) and
[counterexamples.md](counterexamples.md).

## 4. Conformance examples

Conformance compares an independent PHP implementation against scenarios
exported from the Lean refund model. Conformance counts are printed separately
from Lean theorem proofs and are never presented as a universal proof.

```php
use Pest\Formal\Refund\ScenarioFixture;

use function Pest\Formal\conform;

$fixturePath = __DIR__.'/../scenarios/refund.json';
$fixture = ScenarioFixture::fromJson((string) file_get_contents($fixturePath));

conform(
    'manual refund scenarios',
    $fixture,
    new \PestFormalManual\ManualRefundImplementation,
    $fixturePath,
    $replayCommand, // optional closure building a replay command for failures
);
```

Every scenario step compares the implementation's returned kind and state with
the expected model state. A divergence throws `ConformanceFailed` with seed,
scenario, step, expected/observed state and a replay command. Passing output
looks like:

```
Conformance: 1/1 scenarios, 2/2 steps passed, 0 failures (independent PHP conformance; separate from Lean theorem proofs)
```

See [conformance.md](conformance.md), [scenarios.md](scenarios.md),
[refund-model.md](refund-model.md) and [stateful.md](stateful.md). The
standalone `examples/refund` project demonstrates replay history shrinking.

## 5. Reports, manifests and CI

For CI, declare checks in a versioned `pest-formal-checks` v1 manifest:

```json
{
  "schema": "pest-formal-checks",
  "version": 1,
  "checks": [
    {
      "id": "manual-cap",
      "name": "Manual.cap",
      "required": true,
      "kind": "theorem",
      "project": "lean",
      "module": "Manual",
      "declaration": "Manual.cap",
      "expect": "2 + 2 = 4",
      "timeout": 120
    }
  ]
}
```

Run it with stable JSON report output (`pest-formal-report` v1):

```bash
vendor/bin/pest-formal verify --manifest=checks.json --json
```

Exit codes are `0` (all required checks verified), `1` (required check failed),
`2` (usage/config error) and `3` (empty selection). Report entries distinguish
evidence kinds; sampled checks and experimental evidence are never upgraded to
proofs. See [reports.md](reports.md).

## 6. Feature status: stable, experimental and deferred

**Stable for 1.0** (covered by semantic-versioning compatibility):

- Pest DSL (`prove`, `integer`, `boolean`, `finiteEnum`, `forAll`, `assuming`,
  `that`), contracts/attributes, `domainContract`, `conform`, `counterexample`;
- Lean runner/verifier with explicit `AxiomPolicy`, typed property proofs,
  bounded timeouts and diagnostics;
- content-addressed proof cache (internal implementation, documented env/options);
- versioned witness/semantic replay, bounded search/minimizer/replay,
  counterexample CLI;
- refund model, scenarios, conformance runner, stateful helpers/obligations,
  arithmetic model-only safety obligations and differential suite;
- versioned reports/manifests and CLI exit codes;
- optional PHPStan domain-contract rule (explicitly configured, not
  auto-registered);
- self-verification conformance API (`Pest\Formal\SelfVerification\*`).

**Experimental** (opt-in, may change or disappear between minor releases, never
required for a passing CI run):

- opt-in pinned Z3 counterexample backend (`Pest\Formal\Smt\*` and
  `Counterexample\Z3CounterexampleSearch`); `unsat` remains search evidence,
  never a proof;
- PHP source-extraction prototypes (`Pest\Formal\Source\*`); extracted
  obligations are always experimental non-proof evidence while ADR 0001 says
  no-go.

**Deferred / not in 1.0:**

- automatic PHP source translation (**no-go**, ADR 0001) — use the typed DSL and
  explicit model adapters;
- Packagist/registry publication and `v1.0.0` tag (blocked in
  [release-checklist.md](release-checklist.md));
- general SMT solver abstraction; PHP < 8.4; Pest < 5.4; arbitrary unpinned
  Lean toolchains; Windows/non-POSIX.

## 7. Validate the manual in a clean fixture

`fixtures/manual` is a self-contained Pest project. Its validation script copies
it to a clean directory, writes a fresh `composer.json`, installs the package
from the path repository with Composer, runs Pest (named proof, typed property,
counterexample helper, conformance helper), checks installation metadata and
runs the CLI counterexample replay:

```bash
php fixtures/manual/validate.php
```

The script prints:

```
1.0 manual clean fixture validated for <version>: installation, first proof, counterexample replay and conformance passed.
```

The same validation runs as `tests/Feature/ManualFixtureTest.php` and in CI's
`php-and-lean` job. Pass `--work-dir=<dir>` to choose another scratch directory;
generated `vendor/`, `composer.lock`, `.lake/`, `.formal-cache/` and build
outputs are never committed.

## 8. Proof-claims and trusted computing base

The proof-claims audit traces every success-emitting path to evidence,
assumptions, axiom dependencies and translation limits, and records the
self-verification model proofs and independent Lean check. Read
[proof-audit.md](proof-audit.md) and [self-verification.md](self-verification.md)
before relying on a proof claim. In short: Lean proofs are universal only over
the declared typed model and trusted Lean toolchain; sampled PHP checks and
scenario conformance are finite evidence; PHP source translation is no-go; and
contradiction probing is bounded to the supported tactic fragment.
