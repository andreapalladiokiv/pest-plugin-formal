# Method contracts

Pest Formal can describe preconditions (`Requires`), postconditions
(`Ensures`) and class invariants (`Invariant`) for a named PHP method or class.
Pest closures and PHP attributes are discovered into the same source-spanned
representations (`MethodContract`, `ClassInvariant`), so equivalent declarations
produce the same semantic fingerprint.

## Notation

Contract conditions are ordinary PHP expressions. The contract language adds no
names of its own: a word like `count` or `sub` may be a PHP function, a
framework helper or a project function, and a reserved name such as `$result`
can be a method parameter. So the notation follows PHP and refuses anything
outside it:

1. **What PHP can say is written as PHP and means the same.** A parameter is
   `$a`, an instance method call is `$this->sub(...)`, a static method call is
   `self::sub(...)`, and an enum constant is written with its finite enum class
   (`Currency::USD`).
2. **A bare call, `word(...)`, is always refused**, whatever the word. There
   are no contract functions: `count(...)` and `sub(...)` are both refused. If
   the bare name is the contract method's own name, the diagnostic suggests
   `$this->sub(...)` (or `self::sub(...)` for a static method).
3. **Only the contract method itself may be called**, on `$this` for an
   instance method or `self` for a static method. Another method name,
   receiver or class is refused. When the condition calls another name, the
   diagnostic gives both names (the contract calls `sub`, the method is
   `subtract`), so a renamed method is easy to recognize.
4. **The canonical self-call is the returned value.** In `Ensures`, calling
   the method with its own parameters in declared order denotes what it
   returned and does not invoke it again. `$this->sub($a, $b)` is for an
   instance method; `self::sub($a, $b)` is for a static method. Renaming the
   method breaks its contract, which is intended.
5. **Calls in `Requires` are refused** because there is no result yet.
6. **`$result` is not reserved and was removed.** Reserving it makes a method
   with a parameter named `$result` impossible to describe, reads like a local
   variable, and adds a name that the author cannot choose. A call cannot be
   mistaken for a variable and can relate several calls, as Dafny writes
   contracts of functions.
7. **The closure result rule remains.** In `contract()->ensures(...)` the
   result is the first parameter of the closure under any name the method does
   not use (`fn ($r, $a, $b) => $r === $a - $b`); any other unknown name is
   still refused. Attributes and closures state the same expression model and
   have the same fingerprint.

## Receiver, `self` and `static`

A contract belongs to its method's class, so it can read the receiver and the
class members that PHP can name:

- **`$this` and `$this->field`.** In an instance method of a class, `$this` is
  the object the method is called on. `$this->field` reads a mapped field
  (when an explicit `ValueObjectMapping` is registered) or a PHP class property
  found through reflection, including **private** properties. Fields must have
  a supported non-nullable `int`, `bool`, enum or value-object type; missing or
  unsupported fields fail closed with the attribute's source location.
- **`$this->field` in `Ensures`.** Reading a receiver field in `Ensures` is
  accepted only when the field is `readonly`. For a non-readonly field the
  value before the call and the value after the call are ambiguous, so it is
  refused with a diagnostic that names the non-readonly field and states that
  the value before the call cannot be named until Remember (Later). In
  `Requires` a non-readonly field may be read. Discovery, the domain
  resolver/PHPStan rule and runtime checks/`checkContract()` all enforce this.
- **Enum methods.** In a method of an enum, `$this` is the enum case:
  `$this === self::Draft` and exhaustive `match ($this) { ... }` both work.
  Measurement methods of enums can carry contracts just like class methods.
  Field access `$this->field` on an enum case is refused because an enum case
  has no instance fields.
- **Static methods.** `$this` in a static method is refused with a diagnostic
  naming `$this` and explaining that a static method has no receiver object.
- **`self` constants and cases.** `self::Case` names a case of the enum whose
  method carries the contract. `self::CONSTANT` reads an `int`, `bool` or enum
  constant of the class. Constants of other types (string, float, array,
  object, null) are refused by naming the class constant and its type; an
  unknown constant on a class is an unknown class constant, not an unknown
  enum case.
- **`static::CONSTANT`** is accepted only where it cannot differ from
  `self::CONSTANT`: the class is `final`, the constant is `final`, or the
  class is an enum. Otherwise it is refused with an explanation that a
  subclass may change the constant; use `self::CONSTANT` or mark the class or
  constant final.
- **`self` and `static` as types.** `self` works as a parameter and return
  type and `static` as a return type; both resolve to the declaring class (or
  enum) with strict types. When the class is not explicitly mapped, reflection
  supplies its fields for receiver/result reads and `checkContract()`.
- **Traits.** A contract on a trait method resolves `$this`, `self` and
  `static` as the class that uses the trait, including its fields and
  constants. The same resolution is used by discovery, `domainContract()`/
  PHPStan and `checkContract()`.

### Receiver in `contract()` closures

In a PHP closure `$this` is the test object, not the method receiver, so
`contract()` passes the receiver through an explicit named closure parameter.
Declare its name with `->receiver('subject')` (or `->withReceiver('subject')`;
the default is `receiver`) on `PendingContract`:

```php
$contract = contract(Limits::class, 'withTolerance')
    ->receiver('subject')
    ->requires(fn ($subject, $percent) =>
        $subject->used <= self::MAX_PERCENT && 0 <= $percent
    )
    ->ensures(fn ($r, $subject, $percent) =>
        $r->amount === $subject->amount
    )
    ->discover();
```

The receiver parameter may appear anywhere in a `Requires` closure; in an
`Ensures` closure the first parameter is still the result and the receiver
follows it. The name must not collide with a method parameter; a collision is
refused with a clear message telling you to choose another receiver name. Use
of `$this` inside a `contract()` closure is refused with a diagnostic pointing
to the receiver parameter API, because executing that closure would bind `$this`
to the test object. The receiver parameter canonicalizes to the same typed
expression as `$this` in attributes and `self::CONSTANT`/`static::CONSTANT`
resolve the same way, so equivalent attribute and closure contracts keep the
same fingerprint. Receiver method calls such as `$subject->fee($a + 1)` use
the same call rules as `$this->fee($a + 1)`.

## Class invariants (`#[Invariant]`)

```php
use Pest\Formal\Contract\Invariant;

#[Invariant('0 <= $this->percent && $this->percent <= 100')]
final readonly class Discount
{
    public function __construct(public int $percent)
    {
        $percent >= 0 && $percent <= 100 || throw new \InvalidArgumentException('percent');
    }

    #[Ensures('$this->value() === $this->percent')]
    public function value(): int
    {
        return $this->percent > 90 ? 0 : $this->percent;
    }
}
```

`#[Invariant]` goes on a **class** and can be repeated; all its conditions must
hold. Conditions follow the same PHP expression notation as method contracts:
they may read `$this->field` (mapped or reflected, including **private** fields)
and `self::CONSTANT`, with the same receiver/constant/type rules as below.
Method and function calls are refused, and an invariant has no parameters (a
parameter name is an unknown variable with a diagnostic saying invariants have
no parameters). The attribute on an enum or an interface is refused with a
source-located diagnostic. Invariants of **parent classes** and **used traits**
apply too, with trait `$this`/`self` resolved as the class using the trait and
parent invariances checked on the concrete class's fields; an invariant whose
source cannot be resolved fails closed.

`ClassInvariantDiscovery` returns `ClassInvariant` objects with the declaring
class/trait, parsed expression, source span and canonical form. `domainContract()`
and the optional PHPStan rule validate field names, types, constants and source
spans in invariants through the same `DomainContractResolver` rules as method
conditions; `DomainContractResolver::validateInvariants()` is also available
directly, and `validateMethod()` includes class-invariant diagnostics.

**An invariant checks nothing in a running PHP application.** It does not run
on object creation or method calls; a constructor keeps its own runtime checks.
In particular, writing `#[Invariant]` does not replace the constructor's
`InvalidArgumentException` guard (or another guard) in shipped code. It is a
specification used by Pest:

- `checkContract()` generates the receiver object, parameters and nested
  value-object fields from values that satisfy the invariants; the invariant's
  bounds/literals and their neighbours are tried, and small bounded ranges are
  enumerated. An invariant that no value satisfies leaves no satisfying inputs
  and fails the check.
- A returned object of a class with an invariant must satisfy it. If the
  receiver class can change (a mutable/non-readonly property), its actual
  fields are read again after the call and must satisfy the invariant too.
- For `checkContract(Discount::class, '__construct')`, values that satisfy the
  invariant must be accepted and values that do not must be refused with an
  `Exception`; a PHP `Error` is a failure, never a refusal. This needs the
  parameter-to-field relation: promoted constructor parameters or a registered
  `ValueObjectMapping` supply it. Where it is not known, only this is checked:
  an object that was built satisfies the invariant, and the output prints a
  note saying so. Both satisfying and violating values are tried at invariant
  bounds, so a constructor written with `< 100` instead of `<= 100` is found.
- An invariant that no value satisfies fails the constructor check as well.

## Constructor contracts

`#[Requires]` and `#[Ensures]` may be placed on `__construct`.
`checkContract(Class::class, '__construct')` accepts constructors (they have no
return type; discovery/domain validation/PHPStan/checkContract all support the
constructor as a contract method). Constructor `Requires` is a condition on
the arguments; it is not a substitute for the class invariant:

```php
final readonly class Interval
{
    #[Requires('$from <= $to')]
    public function __construct(public int $from, public int $to) {}
}
```

Use `#[Invariant]` for what every object is, and constructor `#[Requires]` for
what the caller must pass that the object does not keep. Objects generated as
method receivers, parameters or nested value objects and built through that
constructor are built only from arguments satisfying its `Requires`; its
bounds and literals are tried. `checkContract()` accepts `__construct` and
requires arguments satisfying `Requires` to be accepted; nothing is claimed
about arguments that violate `Requires`, since `Requires` is the caller's
duty (they are skipped).

Constructor `#[Ensures]` may read `$this->field` as **after-construction state**.
For a constructor the normal non-readonly-field ambiguity rule does not apply:
there is no "before the call" object state, so fields are allowed even when
not `readonly` (documented decision shared with constructor invariants).
Calling the constructor in a condition (`$this->__construct(...)` or any other
call) is refused because a constructor has no result value. `$this` in
constructor `Requires` is refused because the object does not exist yet; use
parameters only there.

Where constructor attributes cannot be applied, the check never ignores them
silently. Most importantly, when a `ValueObjectMapping` builds an object
through a factory instead of the constructor, constructor `Requires`/`Ensures`
are not applied and the sampled check output prints a visible `Note:` saying
so (class invariants still check the built object). If a constructor `Requires`
cannot be related to generated fields because the parameter-to-field mapping is
unknown, generated object construction fails closed with an error instead of
silently dropping the condition.

### Constructor bounds without attributes

When a class has neither `#[Invariant]` nor a constructor `#[Requires]`,
`checkContract()` falls back to finding the accepted bounds of the constructor
(or mapping factory) by halving. For each integer field that has accepted and
refused sampled values, it searches both ends of the accepted range between an
accepted baseline and a refused value, keeping the other fields at accepted
values. After halving it adds the last accepted value, the first refused value
and the neighbours of the accepted value to the checked inputs, so a defect
just inside or just outside the accepted range is exercised. Starting from
`PHP_INT_MAX` or `PHP_INT_MIN`, halving takes about 63 constructor calls per
end (at most 64 per end, at most 128 per field, plus a bounded number of anchor
checks). The number and sequence of calls depend only on the seed and the
deterministic generated inputs, never on ambient state; `details.boundSearch`
records the constructor-call count and found boundaries.

This fallback finds only the edges of **one continuous range**. A constructor
that accepts a non-contiguous set, for example only even numbers, can still
have interior values missed by the sampled check; state that bound with an
attribute (`#[Invariant]` on the class or `#[Requires]` on the constructor)
instead of relying on the fallback. When an attribute states bounds, those
bounds are used as they are by input generation and no halving search is
performed.

## Pest declarations

```php
use function Pest\Formal\contract;

$contract = contract(Subtraction::class, 'sub')
    ->requires(fn ($a, $b) => 0 <= $b)
    ->ensures(fn ($r, $a, $b) => $r === $a - $b)
    ->discover();
```

Closures are parsed symbolically from their source file and are never executed.
The parameter names must match the exact method signature. In an `Ensures`
closure the first parameter is the result, under any name the method does not
use (`$r` above); an unknown name after it is still rejected instead of being
taken for the result. `Requires` closures only take method parameters and keep
the existing syntax. Method calls in `Ensures` closures use the same PHP
notation as attributes, but the receiver must be passed as an explicit closure
parameter declared with `->receiver('subject')` (never `$this`):

```php
$contract = contract(Subtraction::class, 'sub')
    ->receiver('subject')
    ->requires(fn ($subject, $a, $b) => 0 <= $b)
    ->ensures(fn ($r, $subject, $a, $b) => $subject->sub($b, $a) === $a - $b)
    ->discover();
```

Directly referring to `$this` in a `contract()` closure is refused with a
diagnostic pointing to `->receiver('subject')`, because PHP would bind it to
the test object. The receiver form canonicalizes to `$this` and gives the same
expression/fingerprint as the attribute notation.

## PHP attributes (optional)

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

A postcondition names the return value by calling the contract method itself
with its own parameters in their declared order on the matching receiver:
`$this->sub($a, $b)` for an instance method or `self::sub($a, $b)` for a static
method. The call denotes the returned value symbolically; the method is not
called again for that result. A bare call such as `sub(...)` or `count(...)`,
a call with another method name or receiver, `$this->sub(...)` for a static
method and `self::sub(...)` for an instance method are all refused with a
suggestion for the right notation. When another method name is called, the
diagnostic names both the called name and the method (so a renamed method is
easy to spot: the contract calls `sub`, the method is `subtract`). A call in
`Requires` is refused because there is no result yet.

Conditions may also call the method with other arguments, which states rules
that do not repeat the body:

```php
#[Ensures('$this->add($a, $b) === $this->add($b, $a)')]
#[Ensures('$this->normalize($this->normalize($x)) === $this->normalize($x)')]
#[Ensures('$this->fee($a) <= $this->fee($a + 1)')]
```

Static methods use `self::add(...)` and the same rules. Such a call is parsed
in `Ensures`, resolves in domain contracts with argument arity/type validation,
and invokes the real PHP method again when a sampled check runs. The canonical
self-call (`$this->normalize($x)` inside the nested example, or `$this->fee($a)`
on the left) still denotes the returned value and is not invoked again; the
outer `$this->normalize(...)` and `$this->fee($a + 1)` are extra calls. A
failure reports the arguments and result (or error) of every call, canonical
and extra. If arguments of an extra call do not satisfy `Requires` (for example
`$this->fee($a + 1)` when `Requires` bounds `$a <= 5`), that input is discarded
rather than failing; discarded inputs are counted and shown. `modelProof()`
refuses contracts with extra-call conditions because they have no translation
to Lean; use `checkContract()` / `sampledPhpCheck()` sampled evidence instead.

`$result` is not reserved. A method may have a parameter named `$result`, and
`$result` in a condition means only that parameter; the returned value is
always written with the method call notation. For example:

```php
final class Copy
{
    #[Requires('0 <= $result')]
    #[Ensures('$this->copy($result) === $result')]
    public function copy(int $result): int
    {
        return $result;
    }
}
```

Attributes are optional; no attribute is required to use the model-only path. `MethodContractDiscovery` resolves the exact source
method through `nikic/php-parser`, validates the `int`, `bool`, finite enum
(unit or backed) and explicitly mapped immutable value-object parameter and
return types with strict enum case identity, and maps every parameter, result
call and clause expression back to a `file:line:column` source span.
Value-object types require an explicit `ValueObjectMapping` registry passed to
`MethodContractDiscovery`, `ContractChecker`/`checkContract()` or
`ContractInputGenerator`. Attribute condition strings must be plain string
literals; escapes and interpolation are rejected rather than approximated.

If a method has both Pest and attribute declarations, they must be equivalent.
Identical duplicate clauses within one source are collapsed while keeping the
first source span, so a repeated constraint does not falsely conflict with a
single equivalent declaration. Equivalent clauses are represented once with
the shared contract fingerprint; a `Requires`/`Ensures` closure result
parameter and the attribute self-call notation canonicalize to the same result
expression. Conflicting declarations throw `ConflictingContractDeclaration`
and show both source locations. Declarations with unsupported types, unknown
references or invalid calls fail closed with a `ParseException` carrying a
source span.

The standalone [`examples/ledger/`](../examples/ledger/) project combines
attribute contracts over mapped value objects with a Pest `contract()` helper
on integer transfer limits.

## Checking a contract with `checkContract()`

`checkContract()` registers a Pest test that calls the real PHP method on
generated inputs, checks `Ensures` on the actual result, and reports sampled
evidence:

```php
use function Pest\Formal\checkContract;

checkContract(Subtraction::class, 'sub')
    ->seed(42)
    ->withInputs([['a' => 10, 'b' => 3]])
    ->addInput(['a' => 0, 'b' => 0]);
```

For a normal method, the method must be public, have no required constructor
parameters (or be static), and have a contract with at least one `Ensures`
clause (`ContractCheckRefused` otherwise); it must be free of side effects
because it is called many times. `checkContract()` also accepts `__construct`
(public constructor): a constructor check is allowed with constructor
`Requires`/`Ensures` and/or class invariants, and works with the constructor
acceptance/refusal rules and unknown-mapping note described under
[Constructor contracts](#constructor-contracts).
Generated inputs are deterministic for a seed and include `0`, `1`, `-1`,
`PHP_INT_MIN`, `PHP_INT_MAX`, integer literals and derived bounds named in
`Requires` or `Ensures` where `Requires` allows them, seeded pseudo-random
combinations, and inputs from `SatisfyingAssignmentSearch` (including linear
equalities, constant literal multiplication and propagated bounds). The same
extremes and boundaries are generated for value-object fields, receiver fields
and nested value-object fields, so PHP integer overflow in object operations is
caught as a failure rather than hidden. `Requires` filters every generated
candidate. User inputs are strictly normalized (ints, bools, unit/backed enum
cases; enum backing scalars are not coerced) and added to the run.

A sampled check fails closed as `unsupported` ("Too few inputs") when fewer than
the documented minimum of eight inputs were actually checked (and zero always
fails), unless the finite input domain was exhausted: booleans, enums and
bounded integer ranges derived from `Requires` are enumerated and compared with
the inputs attempted, allowing small exhaustive domains such as a single enum
case or a bounded `0..5` range to pass. When a constructor or factory refuses
inputs and the class/constructor has no `#[Invariant]`/`#[Requires]` attribute
bounds, deterministic halving finds both ends of each accepted integer range
and adds the last accepted/first refused values and accepted-value neighbours
(at most 64 constructor calls per end; only edges of one continuous range are
found, so a constructor accepting only even numbers needs an attribute).
Bounds stated by an attribute are used as they are, without a search. See
[Constructor bounds without attributes](#constructor-bounds-without-attributes). Add inputs or relax `Requires` if a contract
genuinely has a tiny non-exhaustive domain.

### Value-object contracts

Methods that take or return explicitly mapped immutable value objects are
checked by running the real method, just like scalar/enum contracts:

```php
final class MoneyCalculator
{
    #[Requires('$left->currency === $right->currency')]
    #[Ensures('$this->subtract($left, $right)->minorUnits === $left->minorUnits - $right->minorUnits')]
    public function subtract(Money $left, Money $right): Money
    {
        return new Money($left->minorUnits - $right->minorUnits, $left->currency);
    }
}
```

Register the mapping with the checker (`new ContractChecker(mappings: $registry)`,
`checkContract(..., mappings: $registry)` or chain `->mapping($mapping)`
/ `->mappings($registry)` on `checkContract()`/`ContractCheckDefinition`).
Pest closure declarations pass mappings via `contract(..., mappings: $registry)`
or `->mappings($registry)` / `->mapping($mapping)` on `PendingContract`.
Conditions read mapped fields of parameters and of the method result
(`$this->subtract($left, $right)->minorUnits`, nested `$outer->inner->value`, enum
fields and enum-case constants). Generated inputs recursively generate field
values, satisfy `Requires`, and construct objects through the mapped
constructor by default. A mapping can instead name a public static factory
method (`->factory('of')`) or a closure factory (`->factory(fn (...) => ...)`),
and each field can name a public accessor method to read hidden/private fields
without a wrapper. The real `Money\Money` class from `moneyphp/money` works this
way: a mapping can map its `amount` as an integer field through the
`getAmount()` accessor (canonical decimal strings are converted losslessly at
the mapping boundary and non-canonical strings are rejected), supply the
`currency` through a closure factory, and leave the constructor's unmapped
currency property to the factory. Traits are allowed when they contribute no
properties/state; traits contributing state are still rejected:

```php
ValueObjectMapping::define(HiddenMoney::class)
    ->field('minorUnits', MappedType::integer(), property: 'amount', accessor: 'amount')
    ->field('currency', MappedType::enum(Currency::class), accessor: 'currency')
    ->factory('of')
    ->build($registry);

ValueObjectMapping::define(\Money\Money::class)
    ->field('amount', MappedType::integer(), property: 'amount', accessor: 'getAmount')
    ->factory(fn (int $amount): \Money\Money => new \Money\Money($amount, new \Money\Currency('USD')))
    ->build($registry);
```

User inputs through `withInputs()`/`addInput()` may be runtime object instances
of the mapped class or associative arrays of mapped field values (nested arrays
and enum cases for nested value objects/enum fields); enum backing scalars are
never coerced. A deliberate domain refusal thrown as an `Exception` by a
constructor or factory (for example a negative amount rejected with
`InvalidArgumentException`) discards that generated input rather than failing:
discarded inputs are counted (`discardedSamples`) and listed in the output with
the readable fields and refusal error. A PHP `Error` from construction (such as
`TypeError` or a call to an undefined function) is a broken constructor/factory
and fails the sampled check as `php_error`; it is never discarded. Mapped
constructors may have unmapped optional parameters when they declare defaults
(the default is used); required unmapped constructor parameters still fail
closed. Classes without a constructor that carry mapped private properties
(including defaulted properties) are instantiated without calling a constructor
and their mapped properties are initialized through reflection. A failing input
is shrunk field by field (recursively for nested value objects) while preserving
the same failure; the minimized input, result and calls are shown readably with
structural fields, not object identity hashes.

What is checked and what is not: For an instance method `checkContract()` also generates the receiver object
that the method is called on: enum receivers generate every enum case, mapped
value-object receivers are constructed through the mapping constructor or
factory, and other receivers use reflected fields (including no-constructor
classes whose private/default properties are initialized through reflection).
Deliberate `Exception` receiver construction refusals are discarded and counted
like parameter refusals, while PHP `Error`s fail as `php_error`; receiver fields
are shown and shrunk as part of the failing input, and a failure shows the
receiver readably (for example `receiver Money{minorUnits: 51, currency: Currency::USD}`
or `receiver OrderState::Confirmed`). Static methods need no receiver. User
inputs may supply the receiver under the `$this` assignment key when needed.

`checkContract()` checks the real method's
returned object and field values for every concrete input it runs, including
conditions over mapped fields, receiver fields and extra method calls. It does **not** prove the
method body, does not run ungenerated inputs, does not translate value-object
conditions to Lean (`modelProof()` fails closed as `unsupported` with
`reason = unsupported_value_object_in_condition`), and does not fix a contract
that simply repeats the method's body. The method must be side-effect free
because it is called many times (including extra calls).

### Multiplication by a constant (decision)

Conditions sometimes need a percentage or tolerance rule such as
`$this->fee($x) * 100 <= $x * 5`. Pest Formal **supports multiplication only when at
least one operand is an integer literal constant** (`$x * 100`, `100 * $x`,
`-2 * $x`). This rule is shared by the symbolic parser (properties, Pest
closures and attributes, including value-object fields), `DeclaredSemantics`,
domain contracts/`DomainContractResolver`, `SatisfyingAssignmentSearch` and
`checkContract()`. `LeanObligationGenerator` emits the literal multiplication
so Lean's `omega` handles it as linear arithmetic; value-object conditions
still fail closed in `modelProof()` because mapped value objects have no Lean
model translation. Variable-times-variable products (`$a * $b`), division,
modulo and floating-point constants are rejected fail-closed at parse/validation
time with a clear diagnostic and source location, so sampled checks and Lean
never disagree about which conditions are supported.

A failing run prints the seed, number of inputs/discarded inputs, the smallest
failing input found by `WitnessMinimizer` while preserving the same failure,
the actual method result, the failed condition and its attribute/file-line
source location, and every canonical/extra call with arguments and result or
error. An exception or a result of the wrong type (for example a `float` after
PHP integer overflow) is a failure. Passing output reports the number of inputs
and explicitly says this is a test with sampled evidence, not a proof; it counts
as `sampled_php_check` in `ContractReport`.

Options are available both as chainable methods and named `checkContract()`
arguments:

```php
checkContract(Subtraction::class, 'sub', seed: 42, inputs: [['a' => 10, 'b' => 3]]);
```

`ContractCheckDefinition` and `ContractChecker` provide the same options
programmatically (`->seed()`, `->withSeed()`, `->withInputs()`, `->inputs()`,
`->addInput()`, `->input()`, `->check()`, `->assertPassed()`). The same seed
gives the same generated inputs; failure output always shows the seed.

### Limits

- The method must be free of side effects: it is called many times (including
  once per extra call in earlier conditions).
- A contract that repeats the method's body repeats its mistakes. Conditions
  simpler than the code find more.
- `checkContract()` is a finite test, not a proof. Proving the method's body is
  out of scope (ADR 0001), and `modelProof()` refuses conditions with extra
  method calls, mapped value-object fields or `$this` receiver
  (`reason = unsupported_receiver_in_condition`) because they have no Lean
  translation. Only integer literal multiplication is translatable to Lean;
  non-literal products are rejected everywhere. Remember (Later) is not part
  of 1.0. Class invariants and constructor contracts are finite sampled check
  guides/checks, not runtime enforcement and not Lean-translated; see the
  constructor unknown-mapping fallback and factory notes above.
- PHP 64-bit integer semantics are real at runtime: overflow to `float`,
  exceptions and wrong result types are reported as failures even though the
  contract expression model uses unbounded mathematical integers.

## Model-only path

Attributes and source contracts are never required. A method without either
declaration discovers as a model-only contract (`isModelOnly()` is true, with
empty `Requires` and `Ensures` lists), and the existing typed property DSL
remains the supported proof boundary. Automatic PHP source translation is
**no-go** in ADR 0001 (`docs/adr/0001-php-source-translation.md`); a discovered
contract does not by itself claim a proof about the PHP method body.

## Source extraction and explicit models

The prototype extractor, rejection boundary, source fingerprints and explicit
`SubtractionModelAdapter` are documented in
[source-extraction.md](source-extraction.md). They never make unvalidated
source translation proof evidence.

## Evidence reporting

How contract evidence distinguishes model evidence, experimental translated
obligations and sampled PHP checks, and how failures map back to PHP source
locations, is documented in [evidence.md](evidence.md).

`ContractEvidenceReporter::modelProof()` never claims that a PHP method body or
returned value was verified. A result-independent `Requires -> Ensures` model
property is reported only as `specification_consistent` (non-successful method
evidence). Postconditions that name the returned value by calling the method
need an explicit result model (`result === <expression>` in the model property);
explicit method result models are unsupported in 1.0 and fail closed as
`unsupported` (or keep the underlying Lean failure status) rather than becoming
method `proven`. `propertyProof()` is `@internal` for self-verification
reporting-policy samples, reports typed property proof evidence only, and is not
method-contract evidence: typed-property and other model-only proofs cannot make
`ContractReport::isSuccessful()` true or `assertPassed()` succeed on their own.
