# Domain contract validation with Pest and PHPStan

Domain contract references are validated before invoking Lean. The Pest adapter
and the optional PHPStan rule call the same shared
`Pest\Formal\Domain\Contract\DomainContractResolver`, so misspelled fields,
stale enum cases and incompatible operand types produce identical
source-located diagnostics in both tools.

## What is validated

A method contract is written with the existing optional `Requires` and
`Ensures` attributes over ints, bools, finite enums and explicitly mapped
immutable value objects, and class invariants use repeatable `#[Invariant]`
class attributes. The resolver reads the method/class signature from PHP source
and validates every clause and invariant expression string before any Lean
project is created. Constructor contracts (`__construct`) are supported even
though a constructor has no return type; `$this->field` in constructor
`Ensures` is allowed as after-construction state (including non-readonly
fields), calls of the constructor are refused, and `$this` in constructor
`Requires` is refused. Invariants of parent classes and used traits are
validated too; an invariant on an enum or interface is refused, and invariant
conditions may read fields (including private fields) and `self::CONSTANT` but
not parameters or call methods.

The passing Money example is in `fixtures/domain/DomainContracts.php`:

```php
final class MoneyLedger
{
    #[Requires('$left->currency === $right->currency')]
    #[Ensures('$this->subtractSameCurrency($left, $right)->minorUnits === $left->minorUnits - $right->minorUnits')]
    #[Ensures('$this->subtractSameCurrency($left, $right)->currency === $left->currency')]
    public function subtractSameCurrency(Money $left, Money $right): Money
    {
        // ...
    }
}
```

`Ensures` names the returned value by calling the contract method itself with
its own parameters in order, as in PHP: `$this->subtractSameCurrency($left,
$right)` for an instance method or `self::method(...)` for a static method;
`Requires` cannot call it because there is no result yet. Every bare call
(`word(...)`, including `count(...)`) is refused, and only the contract method
itself may be called on `$this` (instance) or `self` (static). Other names or
receivers are refused with a diagnostic naming both the called name and the
method (for example the contract calls `sub`, the method is `subtract`).
`Ensures` may also call the method with other arguments (for example
`$this->sum($a, $b) === $this->sum($b, $a)` or `$this->fee($a) <=
$this->fee($a + 1)`); the resolver validates the call's argument count and each
argument's type against the method signature and reports missing/extra
arguments or mismatched types with source locations. These other-argument calls have no Lean translation, so
`modelProof()` refuses them; use `checkContract()`/sampled PHP checks.
`$result` is not reserved: a parameter named `$result` is an ordinary method
parameter, so `$this->subtractSameCurrency($left, $right)->minorUnits` is the field of
the returned value and `$result->minorUnits` is the field of a parameter named
`$result`.

Validation resolves:

- class invariants (`#[Invariant]`) for the class, its parent classes and used
  traits through `DomainContractResolver::validateInvariants()` (also included
  by `validateMethod()`): unknown fields, unsupported field/constant types,
  method calls, parameters, non-Boolean conditions, and invariant attributes
  on enums/interfaces are source-located diagnostics;
- parameter and result names against the exact method signature, including
  field access on a self-call result as in
  `$this->subtractSameCurrency($left, $right)->minorUnits`;
- `$this` as the receiver: in an instance method `$this->field` resolves
  through the explicit `ValueObjectMapping` when registered or through PHP
  reflection for class properties (including private properties). A
  non-readonly field read in `Ensures` is refused as `non_readonly_field`
  because the value before and after the call is ambiguous until Remember
  (Later); `Requires` may read it. `$this` in a static method is refused as
  `static_receiver` naming `$this` and static. In an enum method `$this` is
  the enum case, so `$this === self::Case` and exhaustive `match ($this)` are
  valid; `$this->field` on an enum case is refused as `invalid_field_access`;
- `self::Case` and `self::CONSTANT`/`static::CONSTANT`: enum cases,
  `int`/`bool`/enum class constants are resolved; unsupported constant types
  are refused by naming the class constant and type
  (`unsupported_constant_type`), missing class constants as `unknown_constant`
  (not an unknown enum case), and `static::CONSTANT` on a non-final class and
  non-final constant as `static_constant_not_final` explaining that a subclass
  may change it. Enum classes, final classes and final constants allow
  `static::CONSTANT`. `self`/`static` parameter and return types resolve to the
  declaring/using class (traits resolve `$this`, `self` and `static` as the
  class that uses the trait) with strict value-object/enum types;
- field access `$money->minorUnits` against the explicit `Money` mapping;
  a misspelled field reports `Unknown field minorUnit on value object ...;
  mapped fields: minorUnits, currency` at the field token inside the attribute
  string;
- enum constants such as `Currency::USD` against the finite enum; a stale enum
  case reports `Unknown enum case ...::JPY; declared cases: USD, EUR` at its
  location;
- strict operand types for comparisons and arithmetic. Comparing an integer
  field with an enum field reports `Operator === cannot combine integer and
  enum ... (incompatible operand types)` with the expression's file, line and
  column. Loose comparisons, casts, strings/floats, implicit conversions,
  unknown variables, unsupported calls and malformed finite `match` expressions
  (including empty `match` clauses) fail closed as well.
- constant multiplication: `*` is accepted only when one operand is an
  integer literal constant (`$x * 100`, `100 * $x`, `-2 * $x`), matching the
  symbolic parser, `DeclaredSemantics` and `checkContract()`; variable-times-
  variable products such as `$a * $b` are rejected fail-closed with
  `unsupported_operator` and a source location. The same rule is documented in
  [contracts.md](contracts.md#multiplication-by-a-constant-decision). Unqualified class names
  in contract attributes resolve only through imports or the declaring
  namespace, never through an implicit global fallback. Contract attributes on
  trait methods are resolved from the trait declaration when a class uses that
  trait. The accepted operator grammar matches
  `SymbolicExpressionParser`: `||` and `!` are rejected, and `===`/`!==`
  between mapped value objects is rejected because PHP object identity differs
  from structural field-wise equality.

Each diagnostic is a `DomainDiagnostic` with a code (`unknown_field`,
`stale_enum_case`, `incompatible_operands`, and other fail-closed codes), a
message and an exact `SourceSpan`. `DomainContractReport::describe()` lists the
method, clauses, resolved parameter/result types and every diagnostic;
`assertValid()` throws `DomainContractViolation` with that report.

The standalone [`examples/ledger/`](../examples/ledger/) project applies the
same adapter and optional PHPStan rule to nested ledger value objects and a
failing contract fixture.

## What running the method checks and what it does not

Domain contract validation (`DomainContractResolver`, `DomainContractValidator`,
`domainContract()`, the optional PHPStan rule) is **static validation only**:
it checks that clause names, mapped fields, enum cases, call arity/argument
types and operand types agree with the method signature and registered
`ValueObjectMapping`. It never executes the method.

`checkContract()` is the part that **runs the method**: for instance methods it
also generates the receiver object the method is called on (every enum case for
an enum receiver; the mapped constructor/factory for a mapped value-object
receiver; reflected fields otherwise), builds mapped parameter and receiver
objects through their mappings/factories, calls the method for real, checks
`Ensures` over mapped parameter/result and receiver fields, discards and counts
constructor/factory-refused input combinations (including receiver refusals),
shrinks the failing input field by field including receiver fields (recursively
for nested value objects), and shows the receiver and readable failure. Static
methods need no receiver. Domain validation itself remains static: it never
executes the method and does not enforce the runtime receiver construction
rules.
It remains finite sampled PHP evidence, not a proof: it does not cover
ungenerated inputs, does not prove the method body, and value-object conditions
do not go to Lean (`modelProof()` fails closed). See
[contracts.md](contracts.md#value-object-contracts) for the full mapping,
factory/accessor and `withInputs()` semantics.

## Pest adapter

Use `DomainContractValidator` directly in a Pest test or register a normal Pest
test with the `domainContract()` helper:

```php
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use PestFormalFixture\Domain\FixtureMappingProvider;
use PestFormalFixture\Domain\MoneyLedger;

$registry = new ValueObjectMappingRegistry;
(new FixtureMappingProvider)->register($registry);

$report = (new Pest\Formal\Domain\Contract\DomainContractValidator($registry))
    ->validate(MoneyLedger::class, 'subtractSameCurrency');

$report->assertValid(); // throws DomainContractViolation with spans

// Registers a Pest test named "Domain contract Class::method".
domainContract(MoneyLedger::class, 'subtractSameCurrency', $registry);
```

The Pest adapter never executes contract expressions or invokes Lean when
validation fails. It uses the same `ClassSourceLocator`, `FiniteEnum` and
explicit `ValueObjectMappingRegistry` as the domain model.

## Optional PHPStan rule

PHPStan integration is **optional**. `phpstan/phpstan` is only in
`require-dev`; the package does not auto-register the rule and Pest does not
require PHPStan at runtime. To opt in in a consuming project, add a mapping
provider implementing `Pest\Formal\Domain\ValueObjectMappingProvider` and
register the rule in `phpstan.neon`:

```neon
services:
    -
        class: Pest\Formal\Integration\PHPStan\DomainContractRule
        arguments:
            mappingProviders:
                - App\Domain\FixtureMappingProvider
        tags:
            - phpstan.rules.rule
```

```php
final class FixtureMappingProvider implements ValueObjectMappingProvider
{
    public function register(ValueObjectMappingRegistry $registry): void
    {
        ValueObjectMapping::define(Money::class)
            ->integer('minorUnits')
            ->enum('currency', Currency::class)
            ->build($registry);
    }
}
```

The rule analyzes classes with `Requires`/`Ensures` attributes (including
constructors) and class `Invariant` attributes, and calls the shared
`DomainContractResolver`; it reports the exact same diagnostics as the Pest
adapter with PHPStan's `file` and `line` location and identifier. Mapping
classes and enum classes must be autoloadable in the PHPStan process (for the
repository fixtures they are listed in `bootstrapFiles`).

### Scope and limits

- **In scope:** validating contract attribute expression references against
  method parameter/result types, explicit enum cases, mapped value-object
  fields, and strict operand compatibility before Lean is invoked.
- **Out of scope:** this rule does not prove theorems, generate Lean, execute
  or run methods, translate PHP method bodies (ADR 0001 no-go), typecheck
  method implementations, infer implicit conversions, or discover mappings
  automatically. It validates the contract references only; use
  `checkContract()` for sampled execution over value objects and Pest Formal's
  property/method-contract APIs for proof evidence, and ordinary PHPStan rules
  for general PHP type checking. PHPStan column precision is carried in the
  diagnostic message; PHPStan's JSON/table error location is file and line.

### Fixture invocation

The repository runs real PHPStan processes in
`tests/Feature/DomainContractValidationTest.php` and CI. The passing config
`fixtures/domain/phpstan-passing.neon` exits `0`, while the invalid fixture
exits `1` with four diagnostics:

The issue #64 fixtures add enum, receiver, constant and trait cases in
`fixtures/domain/Issue64Valid.php` and `fixtures/domain/Issue64Invalid.php`
with `phpstan-issue64-valid.neon` and `phpstan-issue64-invalid.neon`.

The passing Money contract uses `fixtures/domain/phpstan-passing.neon`:

```bash
cd fixtures/domain
../../vendor/bin/phpstan analyse -c phpstan-passing.neon --no-progress
../../vendor/bin/phpstan analyse -c phpstan-invalid.neon --no-progress
```

`fixtures/domain/phpstan-invalid.neon` analyzes four broken contracts:
`staleEnumCase` (`Currency::JPY`), `misspelledField` (`->minorUnit`),
`incompatibleOperands` (integer `===` enum) and `unknownReference` (a
lowercase `\pest\formal\contract\requires` attribute referencing `$missing`).
Their lines and messages match the Pest adapter diagnostics asserted by the
test suite.
