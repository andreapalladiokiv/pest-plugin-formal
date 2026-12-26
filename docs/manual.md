# Pest Formal 1.0 manual

Pest Formal is a Pest 5 plugin for checking mathematical properties with Lean 4
and comparing PHP implementations against executable specifications. This
manual is the adopter guide for the 1.0 surface. The supported API is frozen in
[api-stability.md](api-stability.md); version support, compatibility and
deprecation commitments are in [support-policy.md](support-policy.md), and
diagnostic guidance is in [troubleshooting.md](troubleshooting.md).

> **Distribution status.** The 1.0 candidate (`1.0.0`) is prepared and
> validated on `main` from a Composer path repository and from a real
> `composer archive` dist zip archive in clean consumer projects. The
> canonical source repository is
> [`andreapalladiokiv/pest-plugin-formal`](https://github.com/andreapalladiokiv/pest-plugin-formal)
> (`main` branch); the Composer package/vendor remains
> `sanchous98/pest-plugin-formal` by explicit decision. No Packagist/registry
> publication, GitHub release or `v1.0.0` git tag has been performed; tagging
> and publication remain **BLOCKED** pending maintainer authorization, and
> GitHub issue #33 was closed prematurely and needs reopening. See
> [release-checklist.md](release-checklist.md).

## 1. Requirements and installation

Requirements:

- PHP 8.4 or 8.5 on 64-bit Linux/POSIX (PHP 8.4 is the primary development
  target);
- Composer 2;
- Pest 5.4.x (`~5.4.0` in examples so Composer stays on the tested 5.4
  series);
- Lean 4.37.1 installed through [elan](https://github.com/leanprover/elan).
  The package and fixtures pin `leanprover/lean4:v4.37.1` in `lean-toolchain`;
  run commands from the project root so elan selects the pinned toolchain.
- Optional only for consumers: PHPStan 2.x (`phpstan/phpstan ^2.1` in the
  manual/fixture projects, tested with 2.4.x) for the domain-contract rule, and
  pinned Z3 4.13.4 for the experimental opt-in adapter. Neither is required for
  Lean proofs or package runtime. Repository development uses PHPStan level 8
  with `phpstan/phpstan-strict-rules` (`phpstan/phpstan ^2.4`,
  `phpstan/phpstan-strict-rules ^2.1`, configured in root `phpstan.neon`; run
  `composer analyse`); the repository CI also installs pinned Z3 to exercise
  the optional adapter and benchmark.

The package name is `sanchous98/pest-plugin-formal` (vendor retained by
explicit decision) and the license is MIT. The canonical source repository is
[`andreapalladiokiv/pest-plugin-formal`](https://github.com/andreapalladiokiv/pest-plugin-formal)
on `main`. The prepared candidate version is `1.0.0`; `composer.json`
intentionally omits an explicit `version` field, so the candidate version is
supplied explicitly by path-repository `options.versions` for local installs
and by the dist archive package metadata for archive installs.

Install the 1.0 candidate from a local checkout with a Composer path repository:

```json
{
  "require": {
    "php": "^8.4",
    "pestphp/pest": "~5.4.0",
    "sanchous98/pest-plugin-formal": "1.0.0"
  },
  "repositories": [
    {
      "type": "path",
      "url": "../pest-plugin-formal",
      "options": {
        "symlink": true,
        "versions": {
          "sanchous98/pest-plugin-formal": "1.0.0"
        }
      }
    }
  ],
  "minimum-stability": "stable",
  "prefer-stable": true,
  "config": {
    "allow-plugins": {
      "pestphp/pest-plugin": true
    }
  }
}
```

Install and verify:

```bash
composer install --no-interaction --prefer-dist
vendor/bin/pest --version
```

Composer registers `Pest\Formal\Plugin` through the package's `extra.pest`
metadata. Confirm installation by checking that `vendor/pest-plugins.json`
contains the plugin class and that `vendor/bin/pest-formal` exists. A working
end-to-end installation is also exercised by the clean manual fixture below.
After a future authorized registry publication, use the approved registry with
the same exact `1.0.0` version constraint; Packagist/registry publication is
currently blocked and not performed.

The installed package ships a complete runnable example project under
`vendor/sanchous98/pest-plugin-formal/examples/manual/` (the same files are in
the repository at `examples/manual/`). Sections 2-4 work directly in a consumer
project using those files.

## 2. First proof

Create a small Lean project in your repository, for example `lean/`:

```lean
-- lean/lean/Manual.lean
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

Because `srcDir = "lean"` is resolved relative to the directory containing
`lakefile.toml`, the module file must live at `lean/lean/Manual.lean` as shown
above. Create `lean/lean-toolchain` containing the pinned toolchain
`leanprover/lean4:v4.37.1`.

From a Pest test, for example `tests/ManualProofTest.php`, prove the named
theorem:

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

You can also build the Lean project directly from the directory containing
`lakefile.toml`:

```bash
(cd lean && lake build Manual)
```

`prove()` registers a normal Pest test named `Lean proof Manual.cap`. The
verifier runs `lake build Manual`, inspects the exact declaration, checks it is
a theorem, compares its type with the expected proposition when supplied, and
collects transitive axioms. The expected proposition is elaborated with no
extra namespaces opened by the checker and in the root namespace; use qualified
names such as `MyNamespace.Expr` for namespaced declarations (see
[quickstart.md](quickstart.md#verify-a-named-lean-theorem)), and an
unelaboratable proposition is reported as `invalid_statement`. It accepts only
the standard axiom allowlist (`propext`, `Classical.choice`, `Quot.sound`) by
default; `sorryAx` is always rejected. Missing declarations, non-theorems, elaboration failures, statement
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
assumptions unsatisfiable. When the probe cannot decide, deterministic bounded
search derives equality-defined variables and rechecks any candidate with
`DeclaredSemantics`; if satisfiability is still undecided the result is the
fail-closed `satisfiability_unknown`, whose message explains how to supply a
candidate with `->satisfiedBy([...])`, simplify the assumptions or use the
opt-in Z3 adapter.

## 3. Counterexample replay

Witnesses use a portable, versioned JSON format (`pest-formal-witness` v1) that
records the property fingerprint, typed bindings, semantics identity and
assignments. Replay independently rechecks the witness against the declared
unbounded-integer semantics, optionally checks a PHP predicate, minimizes
within a budget, and prints a reproducible replay command.

Copy the shipped manual example files into your consumer project root:

```bash
cp -R vendor/sanchous98/pest-plugin-formal/examples/manual/lean .
cp -R vendor/sanchous98/pest-plugin-formal/examples/manual/counterexample .
cp -R vendor/sanchous98/pest-plugin-formal/examples/manual/scenarios .
cp -R vendor/sanchous98/pest-plugin-formal/examples/manual/src .
mkdir -p tests
cp vendor/sanchous98/pest-plugin-formal/examples/manual/tests/ManualTest.php tests/ManualTest.php
```

The `lean/` copy contains the same `lean/lean/Manual.lean` layout from section
2; if you already created it in section 2 this step simply keeps it in sync.

The shipped `counterexample/property.php` defines a refund-cap property,
`counterexample/witness.json` contains a witness that violates it, and
`counterexample/predicate.php` is the optional concrete PHP predicate. The
shipped `tests/ManualTest.php` is self-contained (it loads the example refund
classes from `src/` and defines `$replayCommand` before using it):

```php
<?php

declare(strict_types=1);

require_once __DIR__.'/../src/ManualRefundService.php';
require_once __DIR__.'/../src/ManualRefundImplementation.php';

use Pest\Formal\Counterexample\MinimizationBudget;
use Pest\Formal\Refund\Scenario;
use Pest\Formal\Refund\ScenarioFixture;
use Pest\Formal\Refund\ScenarioStep;
use Pest\Formal\Witness\Witness;
use PestFormalManual\ManualRefundImplementation;

use function Pest\Formal\conform;
use function Pest\Formal\counterexample;
use function Pest\Formal\integer;
use function Pest\Formal\prove;

$packageRoot = dirname((new ReflectionClass(\Pest\Formal\Plugin::class))->getFileName(), 2);

prove('Manual.cap')
    ->in(__DIR__.'/../lean')
    ->expect('2 + 2 = 4')
    ->timeout(120);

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

$property = require __DIR__.'/../counterexample/property.php';
$witness = Witness::fromJson((string) file_get_contents(__DIR__.'/../counterexample/witness.json'), $property);
$phpPredicate = require __DIR__.'/../counterexample/predicate.php';

$replayCommand = sprintf(
    '%s %s replay --spec=%s --witness=%s --php=%s --budget=200',
    escapeshellarg(PHP_BINARY),
    escapeshellarg($packageRoot.'/bin/pest-formal'),
    escapeshellarg(__DIR__.'/../counterexample/property.php'),
    escapeshellarg(__DIR__.'/../counterexample/witness.json'),
    escapeshellarg(__DIR__.'/../counterexample/predicate.php'),
);

counterexample(
    'manual off-by-one witness',
    $property,
    $witness,
    $phpPredicate,
    new MinimizationBudget(200),
    $replayCommand,
);

$fixturePath = __DIR__.'/../scenarios/refund.json';
$scenarioFixture = ScenarioFixture::fromJson((string) file_get_contents($fixturePath));
$conformanceReplay = static function (int $seed, Scenario $scenario, ScenarioStep $step, ?string $path): string {
    return sprintf(
        '%s vendor/bin/pest --colors=never --filter=%s',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($scenario->name),
    );
};

conform(
    'manual refund scenarios',
    $scenarioFixture,
    new ManualRefundImplementation,
    $fixturePath,
    $conformanceReplay,
);
```

The `counterexample(...)` test passes only when the fresh witness replays as
`refuted` (the assumptions hold and the conclusion is false in the declared
semantics). The same flow is available from the installed CLI:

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

The `conform(...)` call at the end of the complete `tests/ManualTest.php` above
loads `scenarios/refund.json`, runs the independent
`PestFormalManual\ManualRefundImplementation` from `src/ManualRefundImplementation.php`
(which delegates to `PestFormalManual\ManualRefundService` in
`src/ManualRefundService.php`) and builds replay commands for failures with the
`$conformanceReplay` closure. The `use` imports and `require_once` lines are
already part of that complete file; no additional classes or scripts are
needed.

Every scenario step compares the implementation's returned kind and state with
the expected model state. A divergence throws `ConformanceFailed` with seed,
scenario, step, expected/observed state and a replay command. Passing output
looks like:

```
Conformance: 1/1 scenarios, 2/2 steps passed, 0 failures (independent PHP conformance; separate from Lean theorem proofs)
```

See [conformance.md](conformance.md), [scenarios.md](scenarios.md),
[refund-model.md](refund-model.md) and [stateful.md](stateful.md). The
standalone `examples/refund` project in the repository demonstrates replay
history shrinking (repository-only example; it is not shipped in the dist
archive). Additional repository-only examples `examples/ledger`,
`examples/checkout` and `examples/orders` demonstrate value objects/contracts
with PHPStan, arithmetic safety with counterexample replay, and an exhaustive
enum state machine with scenario conformance; validate them from a source
checkout with `php scripts/verify-examples.php --run --clean` or
`composer validate:examples` (see the [README examples
index](../README.md#examples)). That validator is repository-only: in an
installed dist package it detects that the repository-only examples and
development vendor are absent, prints a clear notice and exits `0` without
running examples. It resolves Composer from `FORMAL_COMPOSER`, the active
Composer script's `COMPOSER_BINARY`, or `composer`/`composer.phar` on `PATH`,
and runs child installs/tests with a sanitized environment.

## 5. Reports, manifests and CI

For CI, declare checks in a versioned `pest-formal-checks` v1 manifest. Save
this as `checks.json` in your project root (it refers to the `lean` project
created in section 2):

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
proofs. Contract model evidence is reported only as `specification_consistent`
when a result-independent `Requires -> Ensures` property verifies; that status
is not a method proof, is not successful and serializes with `passed = false`.
Postconditions that name the returned value by calling the contract method
(`$this->sub($a, $b) === $a - $b`) require an explicit result model in the model
property, which is unsupported in 1.0 and fails closed; result-independent
postconditions are reported only as `specification_consistent`.
`propertyProof()` is `@internal` for self-verification reporting-policy samples
and reports typed property proof evidence only; it is not method-contract
evidence, so typed property proofs cannot make `ContractReport::isSuccessful()`
true or `assertPassed()` succeed on their own. See
[reports.md](reports.md), [evidence.md](evidence.md) and [contracts.md](contracts.md).

### Contract checks with `checkContract()`

For a method with `int`, `bool`, finite enum or explicitly mapped immutable
value-object parameters/result and attribute (or Pest-declared)
`Requires`/`Ensures`, `checkContract()` registers a normal Pest test that
generates seeded inputs meeting `Requires`, calls the real PHP method and
checks `Ensures` on its actual result:

```php
use function Pest\Formal\checkContract;

checkContract(Subtraction::class, 'sub')
    ->seed(42)
    ->withInputs([['a' => 10, 'b' => 3]])
    ->addInput(['a' => 0, 'b' => 0]);
```

`checkContract()` also accepts named `seed:`, `inputs:` and `mappings:`
arguments. Generated inputs are deterministic for a seed and include `0`, `1`,
`-1`, `PHP_INT_MIN`, `PHP_INT_MAX`, literals/bounds named in `Requires` or
`Ensures`, seeded combinations and bounded-search assignments (including for
value-object receiver/parameter/nested fields). For constructors without
`#[Invariant]`/`#[Requires]`, accepted integer bounds are found by a
deterministic halving fallback (about 63 constructor calls per end from
`PHP_INT_MAX`, at most 64 per end and 128 per field, keeping other fields at
accepted values) and the last accepted/first refused values and neighbours are
checked; only edges of one continuous range are found, so a non-contiguous
domain such as even numbers needs an attribute, and attribute bounds are used
as they are without a search. For instance methods it also
generates the receiver object that the method is called on (every enum case
for an enum method, mapped objects through the mapping constructor or factory,
reflected fields or reflection for no-constructor private/default fields
otherwise), shows the receiver in failures, discards and counts deliberate
`Exception` receiver/argument construction refusals (PHP `Error`s fail), and
shrinks receiver fields as part of the failing input; static methods need no
receiver. Fewer than eight checked inputs fail as "Too few inputs" unless the
finite input domain was exhausted; maps may omit defaulted constructor
parameters and traits with no state are allowed. Contracts on enum and
trait methods work, trait contracts resolve `$this`, `self` and `static` as the
class using the trait, and attributes read receiver fields (`$this->field`,
including private fields; `Ensures` only for `readonly` fields until Remember
is implemented), `self::Case`, `self::CONSTANT` and final/enum
`static::CONSTANT`, plus `self`/`static` parameter and return types. In
`contract()` closures pass the receiver with `->receiver('subject')` and use
`$subject` in the closure; direct `$this` in a closure is refused because PHP
would bind it to the test object. Equivalent closure and attribute contracts
keep the same fingerprint. See [contracts.md](contracts.md#receiver-self-and-static). A contract without
`Ensures` is refused, and too few inputs satisfying `Requires` fail the test
instead of passing silently. On failure the output shows the seed, the
minimized smallest failing input preserving the failure, the actual result, the
failed condition with its attribute source location, and every canonical/extra
method call's arguments and result. Passing output shows the number of inputs
and explicitly states that this is a test with sampled test evidence, not a
proof; it counts as `sampled_php_check` in `ContractReport`. Conditions may
call the method with other arguments (`$this->add($a, $b) === $this->add($b, $a)`,
`$this->normalize($this->normalize($x)) === $this->normalize($x)`,
`$this->fee($a) <= $this->fee($a + 1)`); those
calls run again and inputs whose call arguments violate `Requires` are
discarded/counted. `modelProof()` refuses extra-call conditions and conditions using `$this`
(no Lean receiver model).

For mapped immutable value objects (for example the `Money`/`Currency` example
in [domain-types.md](domain-types.md)), pass a `ValueObjectMappingRegistry`
(`checkContract(MoneyCalculator::class, 'subtract', mappings: $registry)` or
`new ContractChecker(mappings: $registry)`). Conditions read mapped fields of
parameters and results (`$left->minorUnits`,
`$this->subtract($left, $right)->minorUnits`), including nested value objects and enum
fields. Objects are built from generated field values through the mapped
constructor, a named static factory (`->factory('of')`) or a closure factory;
a field may name an accessor method (`accessor: 'amount'`) to read private
fields without a wrapper. If a constructor/factory throws a deliberate `Exception` refusal for a
generated combination, that input is discarded (counted and shown); a PHP
`Error` fails the check. Unmapped optional constructor parameters use their
defaults. Failing inputs are shrunk field by field, recursively for nested
value objects, and shown readably. The real `Money\Money` class works without a
wrapper through a canonical numeric string accessor such as `getAmount()` and a
factory; traits contributing no state are allowed. User inputs may be mapped objects or associative arrays of field
values. `checkContract()` runs only the checked concrete calls: it does not
prove the body, does not cover ungenerated inputs, and value-object conditions
fail closed in `modelProof()` (no Lean translation). Conditions may multiply by
an integer literal constant (`$this->fee($x) * 100 <= $x * 5`); variable-times-variable
multiplication is rejected everywhere. See
[contracts.md](contracts.md#value-object-contracts) and
[domain-contracts.md](domain-contracts.md#what-running-the-method-checks-and-what-it-does-not).

Limits: the method must be free of side effects because it is called many
times; a contract that repeats the body repeats its mistakes, and conditions
simpler than the code find more; proving the method body is out of scope
(ADR 0001). Attribute-free constructor bound search finds only the edges of
one continuous range (a constructor accepting only even numbers needs an
attribute); attribute bounds are used without a search. See
[contracts.md](contracts.md) and [evidence.md](evidence.md).

## 6. Feature status: stable, experimental and deferred

**Stable for 1.0** (covered by semantic-versioning compatibility):

- Pest DSL (`prove`, `integer`, `boolean`, `finiteEnum`, `forAll`, `assuming`,
  `that`, `satisfiedBy`), contracts/attributes, `contract`, `checkContract`,
  `domainContract`, `conform`, `counterexample`;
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
  never a proof. CI installs pinned Z3 4.13.4 for the benchmark/adapter tests
  while other CI jobs and Lean proofs remain independent of Z3;
- PHP source-extraction prototypes (`Pest\Formal\Source\*`); extracted
  obligations are always experimental non-proof evidence while ADR 0001 says
  no-go.

**Deferred / not in 1.0:**

- automatic PHP source translation (**no-go**, ADR 0001) — use the typed DSL and
  explicit model adapters;
- Packagist/registry publication, GitHub release and `v1.0.0` tag (blocked in
  [release-checklist.md](release-checklist.md); issue #33 was closed
  prematurely and needs reopening);
- general SMT solver abstraction; PHP < 8.4; Pest below 5.4; arbitrary
  unpinned Lean toolchains; Windows/non-POSIX.

## 7. Validate the manual in a clean fixture

> The commands in this section are **repository-only** (run from a checkout of
> the package); an installed consumer should follow sections 1-4 directly.

The repository ships `examples/manual` (also included in the dist archive) and
a validation script `fixtures/manual/validate.php`. The Composer script
`validate:manual` is defined in this repository's `composer.json` and runs that
script:

```bash
# Repository-only: from the package checkout
composer validate:manual
# equivalent direct command:
php fixtures/manual/validate.php
```

The script copies the shipped `examples/manual` project to clean directories,
writes fresh `composer.json` files, installs the package both from the path
repository and from a real `composer archive` dist zip archive, runs Pest
(named proof, typed property, counterexample helper, conformance helper),
checks installation metadata and runs the CLI counterexample replay. The other
repository-only examples (`examples/refund`, `examples/ledger`,
`examples/checkout`, `examples/orders`) are validated by
`scripts/verify-examples.php` and the CI `examples` job. Use
`--channel=path`, `--channel=dist` or `--channel=both` (default) to select
install channels and `--work-dir=<dir>` to choose another scratch directory;
generated `vendor/`, `composer.lock`, `.lake/`, `.formal-cache/` and build
outputs are never committed.

Successful validation prints one line per channel:

```
1.0 manual clean fixture validated for 1.0.0 (path repository): installation, first proof, counterexample replay and conformance passed.
1.0 manual clean fixture validated for 1.0.0 (dist archive): installation, first proof, counterexample replay and conformance passed.
```

The literal section 2 layout (`lean/lean/Manual.lean` with
`srcDir = "lean"`) is built and proved from a clean project by
`tests/Feature/ManualFixtureTest.php`, which also runs this validation script;
the same script runs in CI's `php-and-lean` job.

## 8. Proof-claims and trusted computing base

The proof-claims audit traces every success-emitting path to evidence,
assumptions, axiom dependencies and translation limits, and records the
self-verification model proofs and independent Lean check. Read
[proof-audit.md](proof-audit.md) and [self-verification.md](self-verification.md)
before relying on a proof claim. In short: Lean proofs are universal only over
the declared typed model and trusted Lean toolchain; model-only method-contract
evidence is at most `specification_consistent` (never a PHP method body or
result proof, and explicit result models are unsupported in 1.0); sampled PHP
checks and scenario conformance are finite evidence; PHP source translation is
no-go; and contradiction probing is bounded to the supported tactic fragment.
