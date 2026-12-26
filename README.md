# Pest Formal

Pest Formal is a Pest 5 plugin for checking mathematical properties with
Lean 4 and comparing PHP implementations against executable specifications.

It answers two different questions and keeps them apart:

- **Is the specification right?** Lean proves theorems about a model, for every
  input the assumptions allow.
- **Does the PHP code follow it?** Scenarios and samples run against the real
  code. They cover only what they run.

A proof about a model says nothing about the PHP code by itself. See
[What a result means](#what-a-result-means).

**Status:** 1.0.0 is prepared on `main` and is **not released yet**: there is no
`v1.0.0` tag, GitHub release or Packagist package. What is left to decide is in
[docs/release-checklist.md](docs/release-checklist.md).

## Requirements

| | Allowed | Tested |
| --- | --- | --- |
| PHP | `^8.4`, 64-bit | 8.4 and 8.5 |
| Pest | `^5.4` | 5.4 and 5.5 |
| Lean 4 | pinned `v4.37.1`, installed through [elan](https://github.com/leanprover/elan) | the same |
| System | Linux or another POSIX system | Ubuntu |

Z3 is optional. Details are in [docs/compatibility.md](docs/compatibility.md).

## Installation

The package is called `sanchous98/pest-plugin-formal`; its code is in
[`andreapalladiokiv/pest-plugin-formal`](https://github.com/andreapalladiokiv/pest-plugin-formal).
Until it is on Packagist, install it from there and pin a commit in place of
`<commit>`:

```bash
composer config repositories.pest-formal vcs https://github.com/andreapalladiokiv/pest-plugin-formal
composer require --dev "sanchous98/pest-plugin-formal:dev-main#<commit>"
```

## What it does

- **Named theorems.** `prove()` checks a theorem of your Lean project from Pest:
  that it exists, that it says what `expect()` says, and that it uses only
  allowed axioms.
- **Properties in PHP.** `forAll()`, `assuming()` and `that()` turn PHP closures
  over integers, Booleans and enums into Lean theorems. Assumptions that nothing
  can satisfy are not accepted as a proof.
- **Method contracts.** `#[Requires]` and `#[Ensures]`, or `contract()` in a
  test, state what a method expects and returns; see
  [Contracts in attributes](#contracts-in-attributes).
- **Conformance.** `conform()` replays scenarios of the bundled Lean refund model
  against your PHP code. Other models need a runner of their own, as in
  [`examples/orders`](examples/orders/).
- **State machines.** One description gives bounded exploration, scenarios and
  proof obligations; see [docs/stateful.md](docs/stateful.md).
- **Counterexamples.** Bounded search or Z3 finds an input that breaks a
  property, and the CLI replays and minimizes it.

Start with the [manual](docs/manual.md). See also the
[support policy](docs/support-policy.md),
[API stability](docs/api-stability.md),
[troubleshooting](docs/troubleshooting.md), [changelog](CHANGELOG.md),
[release notes](RELEASE_NOTES.md) and [how to contribute](CONTRIBUTING.md).

## Quickstart

From the root of this repository:

```bash
composer install
lake build Formal
vendor/bin/pest
```

Verify a named Lean theorem from a Pest test under `tests/`, for example
`tests/ProofTest.php`. The repository's root Lean project defines
`Formal.smoke` in `lean/Formal/Basic.lean`; pass the repository root (the
directory containing `lean-toolchain` and `lakefile.toml`):

```php
use function Pest\Formal\prove;

prove('Formal.smoke')
    ->in(__DIR__.'/..')
    ->module('Formal.Basic')
    ->expect('2 + 2 = 4');
```

`->in()` must point at the directory that contains `lean-toolchain` and
`lakefile.toml`; the Lean module path is resolved from that project root, not
from the `lean/` source directory.

The quickstart fixture also defines `Demo.cap` in
`fixtures/quickstart/green/lean/Demo.lean` (useful when running commands from
that fixture directory).

Each `prove()` call registers a normal Pest test named after the theorem, so
ordinary tests are unaffected and Pest `--filter` works as usual. A rejected
proof fails its test with the theorem name, status and diagnostics, producing a
failing Pest exit code. Green and red fixtures live under
`fixtures/quickstart/`; a clean consumer fixture under `fixtures/consumer`
verifies Composer path-repository installation. Full commands and CI details
are in [docs/quickstart.md](docs/quickstart.md). The axiom allowlist and
rejection rules are documented in [docs/axioms.md](docs/axioms.md).

## A refund example

Suppose a payment has 1,000 units captured and 400 already refunded. A request
for 600 should succeed; a request for 601 should fail. The general rule is that
accepting any positive request within the remaining balance preserves the cap.

```php
use function Pest\Formal\integer;
use function Pest\Formal\prove;

prove('an accepted refund preserves the captured amount limit')
    ->forAll(
        captured: integer(),
        refunded: integer(),
        amount: integer(),
    )
    ->assuming(fn ($captured, $refunded, $amount) =>
        0 <= $refunded && $refunded <= $captured
        && 0 < $amount && $amount <= $captured - $refunded
    )
    ->that(fn ($captured, $refunded, $amount) =>
        $refunded + $amount <= $captured
    );
```

The DSL reads the closures symbolically as typed expressions over unbounded
mathematical integers without executing them; Lean checks the implication for
every assignment satisfying the assumptions. The implication alone says
nothing about which requests a PHP method actually accepts. A method that
rejects every request could still obey the cap, which is why the example also
needs scenario conformance checks against an independent PHP implementation.
See [docs/expressions.md](docs/expressions.md),
[docs/properties.md](docs/properties.md),
[docs/refund-model.md](docs/refund-model.md),
[docs/scenarios.md](docs/scenarios.md) and
[docs/conformance.md](docs/conformance.md).

Stateful properties, replay/snapshot equivalence, history shrinking and the
standalone `examples/refund` project are documented in
[docs/stateful.md](docs/stateful.md).

Proof verification artifacts use a content-addressed cache keyed by source,
transitive imports, toolchain, options and axiom policy, with atomic writes,
locks and parallel-worker isolation; see [docs/caching.md](docs/caching.md).

Versioned JSON verification reports, check manifests, replay hints and stable
CI exit codes are documented in [docs/reports.md](docs/reports.md); the tested
PHP/Pest/Lean compatibility matrix and clean consumer fixtures are in
[docs/compatibility.md](docs/compatibility.md).

Bounded deterministic counterexample search and the opt-in Z3 adapter are
documented in [docs/counterexamples.md](docs/counterexamples.md).
Counterexample replay, minimization, the Pest `counterexample()` helper and the
`bin/pest-formal` CLI are documented in [docs/replay.md](docs/replay.md).


Verification outcomes and the portable versioned witness format are documented
in [docs/witnesses.md](docs/witnesses.md).

Method contracts can be declared with Pest closures or optional PHP
`Requires`/`Ensures` attributes and share one source-spanned representation.
Postconditions name the returned value by calling the method itself with its
own parameters in order (`#[Ensures('sub($a, $b) === $a - $b')]`); Pest
`Ensures` closures take the result as their first parameter under any name the
method does not use (`fn ($r, $a, $b) => $r === $a - $b`), and `$result` is not
a reserved name.

```php
use Pest\Formal\Requires;
use Pest\Formal\Ensures;
use function Pest\Formal\checkContract;

final class Subtraction
{
    #[Requires('0 <= $b')]
    #[Ensures('sub($a, $b) === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

checkContract(Subtraction::class, 'sub')->seed(1234);
```

`checkContract()` generates deterministic inputs that satisfy `Requires`,
calls the real method, and evaluates `Ensures` on its result. It reports the
number of checked inputs and explicitly labels the run as sampled test
evidence, not a proof. Extra method calls in `Ensures` (such as
`add($a, $b) === add($b, $a)`) run the method again and show every call on
failure; inputs whose extra-call arguments violate `Requires` are discarded and
counted. Contracts over mapped value objects are checked too, for example:

```php
#[Requires('$left->currency === $right->currency')]
#[Ensures('subtract($left, $right)->minorUnits === $left->minorUnits - $right->minorUnits')]
public function subtract(Money $left, Money $right): Money
```

Register the mapping with `checkContract(..., mappings: $registry)` or
`->mapping(...)` / `->mappings(...)`; mappings support constructor or factory
construction, nested value objects, enum fields and accessor methods for
private fields. The method must be side-effect free because it is called many
times, and a contract that repeats the method body repeats its mistakes.
Sampled checks never prove the method body (see ADR 0001).

### What works with contract attributes

| Attribute feature | Works | Notes |
| --- | --- | --- |
| `Requires` conditions on `int`, `bool` and finite enum parameters | Yes | Calls are refused in `Requires` (there is no result yet). |
| `Ensures` result call with the method's own parameters in order | Yes | `sub($a, $b)` denotes the returned value and is not invoked again. |
| `Ensures` call with other arguments (`add($a, $b) === add($b, $a)`, `fee($a) <= fee($a + 1)`, nested `normalize(normalize($x))`) | Yes, sampled PHP checks | The method is invoked again at runtime and every call shows arguments/result on failure. Arguments that fail `Requires` discard the input and are counted. `modelProof()` refuses these conditions (no Lean translation). |
| `int`, `bool`, unit enum, backed enum and explicitly mapped immutable value-object parameter/result types | Yes | Enums use strict case identity; value-object fields are read through the explicit `ValueObjectMapping` (including nested value objects and enum fields). Value-object contracts require a registered mapping. |
| `ValueObjectMapping` constructor/factory and accessor methods | Yes | Objects are built from generated field values through the mapped constructor or a named/closure factory; a mapping may name a public accessor method per field so classes with private fields/getters work without a wrapper. Constructor/factory refusals discard that input and are counted/shown. |
| `"$result"` parameter and condition name | Yes | No reserved variable; the method call names the returned value. |
| `checkContract(Class::class, 'method')` | Yes | Registers a Pest test that generates seeded inputs meeting `Requires`, builds mapped value objects, invokes the real method, checks `Ensures`, discards constructor/factory-refused inputs, shrinks failures field by field (recursively for nested objects) and reports sampled evidence — a test, not a proof. Configure with `->seed(int)`, `->withInputs([...])`, `->addInput([...])`, `->mapping(...)` / `->mappings($registry)` or named `mappings:`. |
| Constant multiplication (`*` by an integer literal) | Yes, sampled checks and Lean | Literal multiplication is evaluated by `DeclaredSemantics`, validated by domain contracts, translated to Lean `omega`-compatible multiplication, and rejected for variable-times-variable products everywhere. Mapped value-object conditions have no Lean translation, so `modelProof()` fails closed for them. |
| Domain contracts / PHPStan rule | Yes (domain validation only) | Same notation, including other-argument calls, mapped value-object fields, nested field access and constant literal multiplication. Validation does not execute the method. |

`checkContract()` runs the real PHP method on generated/user inputs and checks
mapped fields of parameters and results in `Requires`/`Ensures`. It checks only
those concrete calls: it never proves the method body, never covers ungenerated
inputs, has no Lean translation for value-object conditions (`modelProof()`
refuses them fail-closed), requires at least one checked input satisfying
`Requires` (too few fails; add inputs/relax `Requires`), discards inputs refused
by a constructor/factory and counts/shows them, and requires the method to be
side-effect free. It is finite sampled evidence, counts as
`sampled_php_check` in `ContractReport`, and says so in its output. A contract
without `Ensures` is refused. See
[docs/contracts.md](docs/contracts.md), [docs/evidence.md](docs/evidence.md),
[docs/domain-contracts.md](docs/domain-contracts.md) and
[docs/api-stability.md](docs/api-stability.md). The fail-closed straight-line
source extraction boundary, method source fingerprints and explicit model
adapter are documented in [docs/source-extraction.md](docs/source-extraction.md).
Contract evidence reporting (model proofs, experimental translated obligations
and sampled PHP checks) and source-mapped failures are documented in
[docs/evidence.md](docs/evidence.md).

Immutable value objects are modelled through explicit opt-in field mappings
with strict field types and structural (not PHP object identity) equality;
mapped fields reject mutable state, cycles and implicit conversions with source
locations. The Money example (integer minor units plus a currency enum) and
Lean generation are documented in [docs/domain-types.md](docs/domain-types.md).

Domain contract validation catches misspelled value-object fields, stale enum
cases and incompatible operand types before invoking Lean. The Pest adapter and
the optional PHPStan rule share one resolver and report the same source
locations; see [docs/domain-contracts.md](docs/domain-contracts.md). PHPStan
integration is optional and never auto-registered.

Self-verification (#34) proves translation-evaluation preservation for the
supported integer/Boolean expression fragment by structural induction and a
sound reporting policy in `lean/Formal/SelfVerification.lean`. The actual PHP
translator, declared semantics, axiom policy and evidence reporter are compared
with exported model samples through the `Pest\Formal\SelfVerification`
conformance API, kept separate from the universal Lean proofs. CI also checks a
reviewed theorem manifest directly with pinned Lean in a fresh build without
plugin verdicts or proof cache. See
[docs/self-verification.md](docs/self-verification.md).

The proof-claims and trusted-computing-base audit (#31) traces every
success-emitting path to evidence, assumptions, axiom dependencies and
translation limits, and records adversarial fixtures for vacuous assumptions,
mismatched declarations, stale artifacts and unsupported syntax. See
[docs/proof-audit.md](docs/proof-audit.md).

The boundary between unbounded model integers and PHP 8.4 arithmetic
(overflow promotion, strict typing and exception paths), including the formal
Lean outcome model (`Formal.PhpInt`), its explicit value, overflow,
zero-divisor and `ArithmeticError` outcomes, separate range/divisor safety
obligations for arithmetic expressions such as the naive average, and the
deterministic PHP differential suite that catches rounding/bound mutants, is
documented in [docs/php-semantics.md](docs/php-semantics.md). Automatic PHP source
translation is currently **no-go**; see
[docs/adr/0001-php-source-translation.md](docs/adr/0001-php-source-translation.md).

## Contracts in attributes

`#[Requires]` states what a method expects, `#[Ensures]` what it returns. Both go
on a method of a class and can be repeated:

```php
use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

final class Subtraction
{
    #[Requires('0 <= $b')]
    #[Ensures('$result === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}
```

**An attribute checks nothing by itself**, neither when the method is called nor
when Pest runs. A test has to use it:

```php
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Report\ContractEvidenceReporter;
use Pest\Formal\Report\ContractReport;

it('subtracts as its contract says', function () {
    $contract = (new MethodContractDiscovery())->discover(Subtraction::class, 'sub');

    $evidence = (new ContractEvidenceReporter())->sampledPhpCheck(
        $contract,
        (new Subtraction())->sub(...),
        [['a' => 5, 'b' => 3], ['a' => 0, 'b' => 7]],
    );

    (new ContractReport($contract))->add($evidence)->assertPassed();
});
```

What can be done with the attributes depends on the types of the method:

| | `int` and `bool` only | Also enums and mapped value objects |
| --- | --- | --- |
| Check that names, fields, enum cases and types in the conditions exist: `domainContract()` or the PHPStan rule | yes | yes |
| Run the method on samples and check the conditions: `sampledPhpCheck()` | yes | no |
| Check with Lean that `Requires` implies `Ensures`: `modelProof()` | only where `Ensures` does not name `$result` | no |
| Prove that the method body keeps the contract | no | no |

- **Conditions** are single-quoted strings with `===`, `!==`, `<`, `<=`, `>`,
  `>=`, `+`, `-`, `&&` and `match` over an enum. `||`, `!`, `*`, `/`, calls and
  strings are rejected. `$result` is available in `Ensures` only.
- **Value objects** have to be mapped field by field. A third-party class that
  hides its fields, such as `Money\Money`, does not fit; wrap it in one of your
  own.
- **Other types**, such as `string`, `float`, arrays, nullable and union types,
  are rejected. Samples and proofs also reject parameters with a default value.
- Production code may carry the attributes while the package stays in
  `require-dev`: PHP loads an attribute's class only when something reads it.

Attributes suit small pure methods over integers and flags. For rules about
several calls, their order or an outside system, write a model instead: see
[docs/stateful.md](docs/stateful.md). Details are in
[docs/contracts.md](docs/contracts.md) and
[docs/domain-contracts.md](docs/domain-contracts.md).

## Development checks

Static analysis is configured in `phpstan.neon` at level 8 with
`phpstan/phpstan ^2.4` and `phpstan/phpstan-strict-rules ^2.1` over `src`,
`bin/pest-formal` and `scripts`, and does not require Lean. Code style is
enforced with Laravel Pint (`laravel/pint ^1.33`) using the `per` (PER Coding
Style) preset configured in `pint.json`; generated `vendor`, `build`, `.lake`,
`.formal-cache` and `.phpunit.cache` directories are excluded:

```bash
composer install --no-interaction --prefer-dist
composer analyse
composer lint               # check PHP style with Pint
composer format             # apply Pint formatting
composer test:unit          # fast non-Lean subset
vendor/bin/pest             # full Pest suite (requires Lean)
```

CI runs `composer analyse` and `composer lint` in its own PHP 8.4
static-analysis job. See [CONTRIBUTING.md](CONTRIBUTING.md) for the complete
development workflow.

## Examples

Runnable standalone Pest 5 projects live under `examples/`. Each has its own
`composer.json` and lock, installs this package through a path repository, and
is never required to run the package itself. The shipped `examples/manual/`
project is also included in the dist archive; the other examples are
repository-only (excluded from the archive like `examples/refund`).

| Example | Focus | Docs |
| --- | --- | --- |
| [`examples/manual/`](examples/manual/) | First named Lean proof, typed property, witness replay and refund conformance; validated from clean path and dist installs. | [manual](docs/manual.md), [quickstart](docs/quickstart.md), [conformance](docs/conformance.md) |
| [`examples/refund/`](examples/refund/) | Stateful refund history replay, snapshot restoration, trace shrinking and mutation detection without Lean. | [stateful](docs/stateful.md), [replay](docs/replay.md) |
| [`examples/ledger/`](examples/ledger/) | Double-entry ledger with immutable Money/Entry/Transaction value objects, attribute and Pest contracts, optional PHPStan rule, Lean accounting/replay-split proofs, stateful exploration and a duplicate-id mutation. | [domain types](docs/domain-types.md), [domain contracts](docs/domain-contracts.md), [contracts](docs/contracts.md), [stateful](docs/stateful.md), [reports](docs/reports.md) |
| [`examples/checkout/`](examples/checkout/) | Integer-cent checkout pricing with arithmetic range/divisor safety, PHP overflow risk, bounded counterexample search, witness replay/minimization and proofs. | [PHP semantics](docs/php-semantics.md), [counterexamples](docs/counterexamples.md), [replay](docs/replay.md), [witnesses](docs/witnesses.md) |
| [`examples/orders/`](examples/orders/) | Order/inventory finite state machine with enums and `match`, exhaustive branch proofs, terminal transition mutation rejection, scenario conformance and a stateful property. | [expressions](docs/expressions.md), [scenarios](docs/scenarios.md), [conformance](docs/conformance.md), [stateful](docs/stateful.md) |

Run each example from its own directory with its own Composer install and lock:

```bash
cd examples/ledger
composer install --no-interaction --prefer-dist
vendor/bin/pest
```

Validate example metadata/locks (fast) or all clean installs, Pest suites,
real Lean proofs, PHPStan and mutation checks end-to-end:

```bash
php scripts/verify-examples.php
php scripts/verify-examples.php --run --clean
# equivalent Composer script:
composer validate:examples
```

`scripts/verify-examples.php` / `composer validate:examples` is
**repository-only**: it requires the repository-only examples and development
vendor from a source checkout. Example lock validation checks package metadata,
the lock `content-hash`, and path-repository dist fields; it does not require
the locked reference commit to exist in git history, so squash merges remain
valid. In an installed dist package (which excludes those examples and dev dependencies) it detects the installed distribution,
prints a clear repository-only notice and exits `0` without running examples.
It resolves Composer from `FORMAL_COMPOSER`, Composer's `COMPOSER_BINARY` when
invoked through a Composer script, or `composer`/`composer.phar` on `PATH`, and
runs child installs/tests with a sanitized environment (no ambient `FORMAL_*`,
`PEST_FORMAL_*` or `COMPOSER_*` leakage). For a standalone run without
`composer` on `PATH`, set `FORMAL_COMPOSER` to the Composer executable/phar.

The `examples` CI job runs the clean example installs and mutation checks; the
shipped manual is validated separately from path and dist installs by
`composer validate:manual`.

## What a result means

| Check | Evidence | Limit |
| --- | --- | --- |
| Lean proof | A named theorem checks under the declared assumptions and axiom policy. | The specification may omit a business rule. |
| PHP conformance | PHP agrees with the executable model on the reported scenarios. | Untested inputs can still differ. |
| `checkContract()` | The real PHP method passed every checked generated/seeded/user input satisfying `Requires`, with mapped value-object fields of parameters/results checked, constructor/factory-refused inputs discarded and counted, and failures minimized field by field (recursively for nested objects). | Finite sampled test evidence, not a proof; inputs not generated can still fail. Value-object conditions have no Lean model proof; the method must be side-effect free because it is called many times. |
| Self-verification | Lean proves translation-preservation and reporting-policy properties for the modeled fragment; sampled PHP conformance compares the actual translator/reporter with exported samples. | PHP implementation and model gaps remain, listed in [docs/self-verification.md](docs/self-verification.md). |
| Source verification (research) | A theorem about a translated PHP method. | Depends on faithful translation, including overflow and exceptions. |

The runner should report timeouts, unsupported expressions and unfinished
proofs separately. None of these outcomes establishes a counterexample.
Required checks should fail CI when their evidence is missing.

## Roadmap

Each milestone groups work by the first capability a user can try.
The canonical repository
[`andreapalladiokiv/pest-plugin-formal`](https://github.com/andreapalladiokiv/pest-plugin-formal)
hosts the source on `main`, milestones, issues and pull requests (the links
below point there). The Composer package/vendor remains
`sanchous98/pest-plugin-formal` by explicit decision and is not renamed (see
[docs/support-policy.md](docs/support-policy.md)). Follow the
[milestones](https://github.com/andreapalladiokiv/pest-plugin-formal/milestones)
for progress and the [open issues](https://github.com/andreapalladiokiv/pest-plugin-formal/issues)
for dependencies and acceptance criteria.

| Milestone | Exit criterion |
| --- | --- |
| [0.1 · Lean runner](https://github.com/andreapalladiokiv/pest-plugin-formal/milestone/1) | Run a named Lean theorem from Pest and reject unfinished proofs. |
| [0.2 · Property DSL](https://github.com/andreapalladiokiv/pest-plugin-formal/milestone/2) | Check the refund implication above from a PHP test. |
| [0.3 · PHP conformance](https://github.com/andreapalladiokiv/pest-plugin-formal/milestone/3) | Replay model scenarios against PHP and catch an intentional boundary error. |
| [Research · PHP semantics](https://github.com/andreapalladiokiv/pest-plugin-formal/milestone/4) | Decide which PHP operations can be translated with defensible guarantees. |
| [0.4 · Counterexamples](https://github.com/andreapalladiokiv/pest-plugin-formal/milestone/5) | Find, minimize and replay a failing assignment. |
| [0.5 · PHP source contracts](https://github.com/andreapalladiokiv/pest-plugin-formal/milestone/6) | Report the evidence available for a method contract and its source location. |
| [0.6 · Integer semantics](https://github.com/andreapalladiokiv/pest-plugin-formal/milestone/7) | Detect unsafe intermediate arithmetic and compare boundary cases with PHP. |
| [0.7 · Domain types](https://github.com/andreapalladiokiv/pest-plugin-formal/milestone/8) | Check a Money contract with enums, immutable fields and optional PHPStan diagnostics. |
| [0.8 · Stateful properties](https://github.com/andreapalladiokiv/pest-plugin-formal/milestone/9) | Commands, events, base/preservation obligations, replay and snapshot equivalence, failing-history shrinking and the standalone refund example. |
| [0.9 · CI and release candidate](https://github.com/andreapalladiokiv/pest-plugin-formal/milestone/10) | Freeze the API after testing the candidate in clean consumer projects. |
| [1.0 · Stable release](https://github.com/andreapalladiokiv/pest-plugin-formal/milestone/11) | Audit proof claims, publish the support policy and verify the distributed package. |

The research issues evaluated
[PHP source translation](https://github.com/andreapalladiokiv/pest-plugin-formal/issues/11)
and [Z3 integration](https://github.com/andreapalladiokiv/pest-plugin-formal/issues/12):
source translation is **no-go** (see
[docs/adr/0001-php-source-translation.md](docs/adr/0001-php-source-translation.md)),
while an optional pinned Z3 counterexample backend is approved as an opt-in
adapter (see [docs/smt.md](docs/smt.md) and
[docs/adr/0002-z3-counterexample-backend.md](docs/adr/0002-z3-counterexample-backend.md)).
The roadmap continues with explicit model adapters and bounded counterexample
search.

## Design constraints

- Start with PHP 8.4, Pest 5 and a pinned Lean 4 toolchain in development and CI.
- Keep the Lean runner independent of the Pest adapter.
- Reject unsupported syntax with a source location. Never silently weaken a property.
- Treat Lean projects and PHP tests as executable code. Run untrusted contributions
  in isolated CI jobs without secrets.

## Contributing

Pick an issue with satisfied dependencies. For a new proof rule, include a
property that should pass and a closely related one that must fail. For a
conformance failure, include the seed or minimal replayable input, the expected
model outcome and the observed PHP outcome. See
[CONTRIBUTING.md](CONTRIBUTING.md) for the full contribution, testing and
release-safety policy, and [docs/manual.md](docs/manual.md) for installation,
first proofs, counterexample replay and conformance examples validated by the
clean `fixtures/manual` fixture (`php fixtures/manual/validate.php`).
