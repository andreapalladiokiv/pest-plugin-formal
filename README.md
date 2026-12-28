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
- **Method contracts and class invariants.** `#[Requires]` and `#[Ensures]`,
  `#[Invariant]` on a class, or `contract()` in a test, state what a method
  expects, returns and what every object of a class is; see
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
`Requires`/`Ensures`/`Invariant` attributes and share one source-spanned
representation:
conditions are ordinary PHP expressions and postconditions name the returned
value by calling the method itself with its own parameters in order
(`$this->sub($a, $b)`, or `self::sub($a, $b)` for a static method), Pest
`Ensures` closures take the result as their first parameter under any unused
name, and `$result` is not reserved. Conditions also read the receiver
(`$this->field`, mapped or reflected including private fields; `$this` is the
enum case in an enum method), class constants and enum cases
(`self::Case`, `self::CONSTANT`, and `static::CONSTANT` where final/enum),
and use `self`/`static` as types. `$this` in a static method is refused;
`$this->field` in `Ensures` requires a `readonly` field until `Remember`
(Later) names the prior value; trait contracts resolve `$this`/`self`/`static`
as the class using the trait. `checkContract()` generates inputs and the
receiver object (enum cases or mapped value objects), calls the real method,
checks `Ensures` on its result, discards/counts receiver or parameter
construction refusals and shrinks receiver fields with the input.
`#[Invariant]` on a class states what every object of that class is, including
inherited and used-trait invariants; `checkContract()` generates receiver,
parameter and nested objects satisfying invariants, checks returned objects,
and checks mutable receivers again after the call. Constructors can carry
`#[Requires]`/`#[Ensures]` and be checked with
`checkContract(Class::class, '__construct')`; an invariant is also checked
against values the constructor accepts or refuses. In
`contract()` closures the receiver is passed with `->receiver('subject')` and
used as `$subject` (never `$this`, which is the test object) with the same
fingerprint as attributes. See
[Contracts in attributes](#contracts-in-attributes),
[docs/contracts.md](docs/contracts.md),
[docs/domain-contracts.md](docs/domain-contracts.md) and
[docs/evidence.md](docs/evidence.md). The fail-closed straight-line source
extraction boundary, method source fingerprints and explicit model adapter are
documented in [docs/source-extraction.md](docs/source-extraction.md). Contract
evidence reporting (model proofs, experimental translated obligations and
sampled PHP checks) and source-mapped failures are documented in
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
    #[Ensures('$this->sub($a, $b) === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}
```

**An attribute checks nothing in a running application**, neither when the
method is called nor when Pest runs; in particular `#[Invariant]` checks
nothing at runtime, so a constructor keeps its own runtime checks. A test has
to use the attributes:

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

Class invariants and constructor contracts state different things:

```php
use Pest\Formal\Contract\Invariant;
use Pest\Formal\Contract\Requires;

#[Invariant('0 <= $this->percent && $this->percent <= 100')]
final readonly class Discount
{
    public function __construct(public int $percent)
    {
        $percent >= 0 && $percent <= 100 || throw new \InvalidArgumentException('percent');
    }
}

final readonly class Interval
{
    #[Requires('$from <= $to')]
    public function __construct(public int $from, public int $to) {}
}
```

Use **`#[Invariant]`** for what every object of a class always is (properties
it keeps, including inherited fields and used-trait invariants); use
**`#[Requires]` on a constructor** for a condition on arguments that the object
does not keep (`$from <= $to` above); use **`#[Ensures]` on a constructor** for
what the constructor guarantees about `$this->field` after construction.
Constructor `Requires` filters generated objects built through that
constructor; `#[Invariant]` and constructor contracts are checked by
`checkContract(Class::class, '__construct')`. When an object is built by a
`ValueObjectMapping` factory instead of its constructor, constructor
`Requires`/`Ensures` are not applied and the check prints a visible note (class
invariants still check the built object). Where a constructor's
parameter-to-field mapping is unknown, constructor checking falls back to
checking only that built objects satisfy the invariant and says so in the
output.

For automatic input generation, register a Pest test with `checkContract()`:

```php
use function Pest\Formal\checkContract;

checkContract(Subtraction::class, 'sub')->seed(1234);
```

`checkContract()` generates deterministic inputs that satisfy `Requires` and
class invariants (including boundaries such as `0`, `1`, `-1`,
`PHP_INT_MIN`, `PHP_INT_MAX` and bounds/literals named in `Requires`,
`Invariant` or `Ensures`, for scalar parameters and for value-object
receiver/parameter/nested fields), calls the real method and evaluates
`Ensures` on its actual result. Returned objects and mutable receivers after
the call are checked against class invariants. `checkContract(Class::class,
'__construct')` accepts constructors: values satisfying the invariant and
constructor `Requires` must be accepted, values violating the invariant must be
rejected with an `Exception`, and `Error`s fail; when the parameter-to-field
mapping is unknown it checks only built objects and prints a note. Failures
show the seed, the smallest failing input found, the method result, the failed
condition and its source location. Exceptions, PHP `Error`s during construction
or a result of the wrong type (for example a `float` after integer overflow)
fail the test; only deliberate `Exception` constructor/factory refusals are
discarded and counted. Fewer than eight checked inputs fail as "Too few inputs"
unless the finite input domain was exhausted; add inputs with
`->withInputs([...])`/`->addInput([...])`. A non-constructor contract without
`Ensures` is refused, as is a constructor with no `Requires`, `Ensures` or
class invariant. The output reports the number of checked inputs and labels the
run as sampled test evidence, not a proof, and counts as `sampled_php_check`
evidence in `ContractReport`. For constructors without an `#[Invariant]` or
`#[Requires]` attribute, integer field bounds are found by deterministic
halving (about 63 constructor calls per end from `PHP_INT_MAX`, at most 64 per
end and 128 per field), keeping other fields at accepted values, and the last
accepted/first refused values and accepted-value neighbours are checked. This
fallback finds only the edges of one continuous range: a constructor accepting
only even numbers needs an attribute. Bounds stated by `#[Invariant]` or
`#[Requires]` are used as they are, without a search.

What can be done with the attributes depends on the method's types:

| | `int`, `bool`, enums | Also mapped value objects |
| --- | --- | --- |
| Write conditions as PHP expressions (`$this->m(...)` / `self::m(...)`, no bare calls) | yes | yes |
| Read the receiver `$this->field` (mapped or reflected, including private fields), enum `$this`/`match ($this)`, `self::Case`/`self::CONSTANT`, final/enum `static::CONSTANT`, and `self`/`static` parameter and return types | yes | yes (explicit mapping where registered, reflection for receiver properties) |
| Read `$this->field` in `Ensures` | only `readonly` fields; non-readonly is refused until Remember (Later) names the value before the call (`Requires` may read it). On a constructor `Ensures`, fields are allowed as after-construction state, including non-readonly fields | same rule |
| Class invariants `#[Invariant]` (repeatable on a class; conditions read `$this->field` including private fields and `self::CONSTANT`, no parameters or method calls; parent classes and used traits apply; enum/interface refused) | yes; tried in generation and checked on receiver/parameters/returned objects/constructors and mutable receivers after the call | yes, with mapped/reflected fields; nested value objects included |
| Constructor contracts `#[Requires]`/`#[Ensures]` on `__construct`, checked by `checkContract(Class::class, '__construct')`; constructor `Requires` also constrains generated objects built through the constructor | yes; constructor calls in conditions and `$this` in constructor `Requires` refused; `$this->field` allowed in constructor `Ensures`; factory-built objects print a visible note instead of silently ignoring constructor attributes | yes |
| Contracts on enum and trait methods | yes; trait `$this`/`self`/`static` resolve as the class using the trait | yes |
| Check names, fields, enum cases, constants and types in conditions: `domainContract()` or the PHPStan rule | yes | yes |
| Run the method on samples, generating the receiver object/case and shrinking receiver fields: `sampledPhpCheck()` / `checkContract()` | yes | yes, with an explicit `ValueObjectMapping` for mapped value objects (reflection fields for the receiver) |
| Check `Requires` implies `Ensures` with Lean: `modelProof()` | yes where `Ensures` is result-independent and has no extra calls and conditions do not use `$this`; reports `specification_consistent`, never a method proof | no |
| Prove that the method body keeps the contract | no | no |

- **Conditions are ordinary PHP expressions** written as single-quoted strings
  with `===`, `!==`, `<`, `<=`, `>`, `>=`, `+`, `-`, `&&`, `match` over an enum,
  and `*` by an integer literal. `||`, `!`, `/`, variable-times-variable `*`
  and strings are rejected. **Bare calls `word(...)` are always refused**
  (including `count(...)` and `sub(...)`); a bare call of the contract method
  suggests `$this->sub(...)` (or `self::sub(...)` for a static method). Only
  the contract method itself may be called, and only on `$this` for an instance
  method or `self` for a static method; another name or receiver is refused,
  and a renamed method diagnostic gives both names (`the contract calls sub,
  the method is subtract`). The method called with its own parameters in
  declared order names the returned value (`$this->sub($a, $b)` or
  `self::sub($a, $b)`) and is not called again; calls in `Requires` are
  refused because there is no result yet. In `Ensures`, additional calls with
  other arguments (for example `$this->add($a, $b) === $this->add($b, $a)` or
  `$this->fee($a) <= $this->fee($a + 1)`) run the method again and show every
  call on failure; inputs whose call arguments violate `Requires` are
  discarded and counted. `modelProof()` refuses such calls.
- **`$result` is not reserved**: contracts add no names of their own, because
  any word may be a PHP function, a framework or project name, and `$result`
  may itself be a method parameter. `$result` in a condition means only that
  parameter. Pest `Ensures` closures take the result as their first parameter
  under any name the method does not use: `fn ($out, $a, $b) => $out === $a - $b`.
  Unknown names are still rejected.
- **Receiver, `self` and `static`**: in attributes `$this` is the method
  receiver; in an enum method it is the enum case (`$this === self::Draft`,
  exhaustive `match ($this)`), and `$this` in a static method is refused.
  `$this->field` reads mapped fields (explicit `ValueObjectMapping`) or
  reflected class properties including private ones; in `Ensures` the field
  must be `readonly` or it is refused because the value before and after the
  call is ambiguous until Remember (Later). `self::Case` and `self::CONSTANT`
  read enum cases and `int`/`bool`/enum constants (other constant types are
  refused by name); `static::CONSTANT` is accepted only when the class or
  constant is final or the class is an enum, otherwise it is refused because a
  subclass may change it. `self` works as a parameter and return type and
  `static` as a return type. In `contract()` closures pass the receiver
  explicitly with `->receiver('subject')` (or `->withReceiver(...)`) and use
  `$subject` in the closure; `$this` in a closure is refused because PHP would
  bind it to the test object. The closure and attribute forms canonicalize to
  the same expression and fingerprint.
- **Value objects** are mapped field by field. A mapping can construct objects
  through the constructor or a named/closure factory, support nested value
  objects and enum fields, and name an accessor method per field so classes
  with hidden fields (including the real `Money\Money` class from
  `moneyphp/money`) can be used without a wrapper. Traits with no state are
  allowed; traits contributing properties are rejected. Integer fields can use
  a canonical decimal-string accessor (lossless, non-canonical strings
  rejected), unmapped optional constructor parameters use their defaults, and
  classes without constructors are built from private/default properties
  through reflection. Deliberate `Exception` constructor/factory refusals
  discard the input (counted/shown); PHP `Error`s such as `TypeError` or an
  undefined function fail the check as `php_error`. A failing input is shrunk
  field by field and shown readably. Object and nested fields also receive the
  integer boundary values, and checks with fewer than eight non-exhaustive
  checked inputs fail as "Too few inputs" (exhaustive finite domains pass).
- **Other types**, such as `string`, `float`, arrays, nullable and union types,
  are rejected. Samples and proofs also reject parameters with a default value.
- Production code may carry the attributes while the package stays in
  `require-dev`: PHP loads an attribute's class only when something reads it.

`checkContract()` calls the method many times, so it must be side-effect free.
A contract that repeats the method's body repeats its mistakes; conditions
simpler than the code find more. Proving the method body stays out of scope
(ADR 0001). Attributes suit small pure methods over integers, flags, enums and
mapped value objects. For rules about several calls, their order or an outside
system, write a model instead: see [docs/stateful.md](docs/stateful.md).
Details are in [docs/contracts.md](docs/contracts.md),
[docs/domain-contracts.md](docs/domain-contracts.md) and
[docs/evidence.md](docs/evidence.md).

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
| `checkContract()` | The real PHP method passed every checked generated/seeded/user input satisfying `Requires` and class invariants, with the receiver object/enum case generated and shown in failures (receiver fields shrunk as part of the input), mapped value-object fields of parameters/results checked, returned objects and mutable receivers after the call checked against class invariants, constructors checked for accepting invariant/Requires-satisfying values and refusing invariant-violating values (exception refusals counted; construction `Error`s fail), deliberate `Exception` constructor/factory refusals discarded and counted, attribute-free constructor integer bounds found by deterministic halving at both ends (last accepted/first refused values and neighbours checked, bounded calls depending only on seed; only one continuous range's edges, so even-numbers-only constructors need an attribute; attribute bounds used without a search), at least eight checked inputs or an exhaustive finite domain required, and failures minimized field by field (recursively for nested objects). | Finite sampled test evidence, not a proof; inputs not generated can still fail. `#[Invariant]` checks nothing in a running application. Attribute-free bound search finds only edges of one continuous range. Value-object and `$this` receiver conditions have no Lean model proof; the method must be side-effect free because it is called many times. |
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
