# Method contracts

Pest Formal can describe preconditions (`Requires`) and postconditions
(`Ensures`) for a named PHP method. Pest closures and PHP attributes are
discovered into the same `Pest\Formal\Contract\MethodContract` representation,
so equivalent declarations produce the same semantic fingerprint.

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
the existing syntax. Other-argument method calls are accepted in `Ensures`
closures too (for example `fn ($r, $a, $b) => $r === sub($b, $a)`), and
canonicalize to the same expression/fingerprint as the attribute notation.

## PHP attributes (optional)

```php
use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\Requires;

final class Subtraction
{
    #[Requires('0 <= $b')]
    #[Ensures('sub($a, $b) === $a - $b')]
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}
```

A postcondition names the return value by calling the contract method itself
with its own parameters in their declared order. The call denotes the returned
value symbolically; the method is not called again for that result. Only the
contract method itself may be called: a PHP function such as `count` or another
method is refused, and the diagnostic names both the called name and the
method (so a renamed method is easy to spot: the contract calls `sub`, the
method is `subtract`). A call in `Requires` is refused because there is no
result yet.

Conditions may also call the method with other arguments, which states rules
that do not repeat the body:

```php
#[Ensures('add($a, $b) === add($b, $a)')]
#[Ensures('normalize(normalize($x)) === normalize($x)')]
#[Ensures('fee($a) <= fee($a + 1)')]
```

Such a call is parsed in `Ensures`, resolves in domain contracts with
argument arity/type validation, and invokes the real PHP method again when a
sampled check runs. The canonical self-call (`normalize($x)` inside the nested
example, or `fee($a)` on the left) still denotes the returned value and is not
invoked again; the outer `normalize(result)` and `fee($a + 1)` are extra calls.
A failure reports the arguments and result (or error) of every call, canonical
and extra. If arguments of an extra call do not satisfy `Requires` (for example
`fee($a + 1)` when `Requires` bounds `$a <= 5`), that input is discarded rather
than failing; discarded inputs are counted and shown. `modelProof()` refuses
contracts with extra-call conditions because they have no translation to Lean;
use `checkContract()` / `sampledPhpCheck()` sampled evidence instead.

`$result` is no longer reserved. A method may have a parameter named `$result`,
and `$result` in a condition means only that parameter; the returned value is
always written with the method call notation. For example:

```php
final class Copy
{
    #[Requires('0 <= $result')]
    #[Ensures('copy($result) === $result')]
    public function copy(int $result): int
    {
        return $result;
    }
}
```

Attributes are optional; no attribute is required to use the model-only path. `MethodContractDiscovery` resolves the exact source
method through `nikic/php-parser`, validates the `int`, `bool` and finite enum
(unit or backed) parameter and return types with strict enum case identity,
and maps every parameter, result call and clause expression back to a
`file:line:column` source span. Value-object contract types are separate (#63). Attribute condition strings must be
plain string literals; escapes and interpolation are rejected rather than
approximated.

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

The method must be public, have no required constructor parameters (or be
static), have a contract with at least one `Ensures` clause (`ContractCheckRefused`
otherwise), and be free of side effects because it is called many times.
Generated inputs are deterministic for a seed and include `0`, `1`, `-1`,
`PHP_INT_MIN`, `PHP_INT_MAX`, integer literals and derived bounds named in
`Requires` where `Requires` allows them, seeded pseudo-random combinations, and
inputs from `SatisfyingAssignmentSearch` (including linear equalities and
propagated bounds). `Requires` filters every generated candidate. User inputs
are strictly normalized (ints, bools, unit/backed enum cases; enum backing
scalars are not coerced) and added to the run. Too few inputs satisfying
`Requires` (zero checked inputs) fails the test instead of passing silently;
add inputs or relax `Requires`.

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
  method calls because they have no Lean translation.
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
