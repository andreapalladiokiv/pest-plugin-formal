# Immutable value objects and explicit field mappings

Domain types are opt-in. A PHP class becomes a modelled value object only when
an explicit `Pest\Formal\Domain\ValueObjectMapping` maps every immutable
property to a supported field type (`int`, `bool`, a finite PHP enum, or
another explicitly mapped value object). The mapping is validated against the
PHP source before any Lean is generated.

## Money example

`fixtures/domain/PaymentState.php` defines an immutable `Money` with integer
minor units and a `Currency` enum:

```php
final readonly class Money
{
    public function __construct(
        public int $minorUnits,
        public Currency $currency,
    ) {}

    public function subtract(self $other): SubtractionOutcome
    {
        if ($this->currency !== $other->currency) {
            return SubtractionOutcome::currencyMismatch($this->currency, $other->currency);
        }

        return SubtractionOutcome::ok(new self(
            $this->minorUnits - $other->minorUnits,
            $this->currency,
        ));
    }
}
```

Declare the explicit mapping with source spans from the PHP class:

```php
use Pest\Formal\Domain\MappedType;
use Pest\Formal\Domain\ValueObjectMapping;

$mapping = ValueObjectMapping::define(Money::class)
    ->field('minorUnits', MappedType::integer())
    ->field('currency', MappedType::enum(Currency::class))
    ->build();
```

Equivalent sugar is `->integer('minorUnits')->enum('currency', Currency::class)`.
Field names default to the PHP property name; a `property` argument maps an
explicit domain field name to a differently named PHP property. A field can
also name a public zero-argument accessor method (`accessor:`) to read a hidden
or private field without a wrapper, and the mapping can name a construction
factory instead of the public constructor:

```php
// HiddenMoney has private readonly $amount/$currency, a private constructor,
// a public static of() and public amount()/currency() accessors.
$mapping = ValueObjectMapping::define(HiddenMoney::class)
    ->field('minorUnits', MappedType::integer(), property: 'amount', accessor: 'amount')
    ->field('currency', MappedType::enum(Currency::class), accessor: 'currency')
    ->factory('of') // or ->factory(fn (int $amount, Currency $currency) => ...)
    ->build($registry);
```

A named factory method must be public and static, and its parameters must match
the mapped fields in mapping order and type; a closure factory is called with
the field values in mapping order. When a factory is declared it constructs the
whole object, so properties not named by the mapping (for example a currency
chosen by the factory) may be supplied by the factory and are not modeled.
Unmapped constructor parameters are allowed when they declare defaults (the
default is used); required unmapped parameters are rejected. `ValueObjectValue::toObject()`
and `ValueObjectSemantics::toObject()`/`object()` build runtime objects through
the mapping's factory or constructor (or reflection for a no-constructor class
with mapped private/default properties); `fromObject()` reads fields through
the named accessor when present (falling back to the mapped property). An
integer field may map a canonical decimal string property/accessor/parameter
when an accessor is named (lossless conversion at the mapping boundary,
non-canonical strings rejected); otherwise implicit conversions are rejected.
The real `Money\Money` class is supported through a `getAmount()` accessor and
a factory; traits are allowed when they contribute no properties/state.
Mapping validation rejects unknown/wrong-type accessors, missing or non-public
factories, factory arity/type/order mismatches, and non-public constructors
without a factory.

## Structural equality and strict field values

`ValueObjectValue::of($mapping, [...])` checks every field strictly and rejects
missing/unknown fields and implicit conversions outside the mapping (a numeric
string for `int`, a backing string for an enum, a different enum class, or a
bool where an `int` is mapped) with the PHP property's source location.

`ValueObjectSemantics` compares mapped objects recursively by fields, never by
PHP object identity (`===` on the objects themselves):

```php
$registry = new ValueObjectMappingRegistry;
$registry->register($mapping);
$semantics = new ValueObjectSemantics($registry);

$semantics->equals(new Money(1000, Currency::USD), new Money(1000, Currency::USD)); // true
$semantics->equals(new Money(1000, Currency::USD), new Money(1000, Currency::EUR)); // false
```

## Rejected mappings

Validation fails closed with a `DomainDefinitionException` carrying a
`file:line:column` span and reason:

- non-final classes and any mutable public/protected, untyped, unmapped or
  multiply mapped property; private non-readonly properties are accepted only
  when no non-constructor method assigns to them; static properties are not
  mapped; traits contributing properties/state are rejected fail-closed, while
  traits with no state are allowed;
- required constructor parameters not covered by the mapping (defaulted
  optional parameters are allowed), or properties/constructor types that differ
  from the mapped type (for example a `string $minorUnits` property mapped as
  `int` without a canonical-string accessor; implicit conversions outside the
  mapping are rejected);
- accessor methods that are unknown, non-public/static, take required
  parameters or declare a return type incompatible with the mapped field;
- factory methods/closures that are missing, non-public/non-static, variadic,
  by-reference or have wrong parameter count/order/types, and non-public
  constructors without a factory;
- non-canonical integer strings returned by a canonical-string accessor, or
  integer strings outside PHP int range;
- nested `MappedType::valueObject(...)` references that have no registered
  explicit mapping when `ValueObjectMappingRegistry::validate()` runs;
- cyclic value-object field mappings, reported with the closing field span and
  the cycle path (`NodeA -> NodeB -> NodeA`).

## Lean generation

`ValueObjectLeanGenerator` emits one Lean `inductive` per referenced finite enum
and one `structure` per mapped value object with `deriving DecidableEq, BEq,
Repr`, plus an extensionality theorem per structure. Equality is field-wise
structural equality over mapped fields, not PHP object identity. Generated
type names use fixed `PestFormalEnum_` / `PestFormalValueObject_` prefixes,
enum constructors use `case_`, and structure fields use `field_`, so common
PHP names cannot collide with Lean keywords, core declarations or
auto-generated recursor/projection declarations (`Type`, `Option`, `Rec`/`rec`,
`mk`, and so on). Its optional `ClassSourceLocator` constructor parameter is
retained for backward compatibility.

`ValueObjectLeanVerifier` writes the generated module into an isolated Lean
project and verifies every extensionality theorem with real Lean. The model-only
Money theory also lives in `lean/Formal/Money.lean`: same-currency subtraction
yields an `.ok` Money with the minor-unit difference, mismatched currencies
yield the explicit `.currencyMismatch` outcome, and structural equality is
provable by `decide` for distinct equal-valued terms. Automatic PHP source
translation remains no-go per ADR 0001; these are explicit model mappings.

A fuller runnable example with `Currency`, `Money`, `Entry` and nested
`Transaction` mappings, contracts, PHPStan checks and Lean structural/property
proofs is in [`examples/ledger/`](../examples/ledger/).

## Validation boundary

The PHPStan rule and the Pest validation adapter share the same name, enum
case, field and operand-type resolution. See
[domain-contracts.md](domain-contracts.md); PHPStan integration is optional.
