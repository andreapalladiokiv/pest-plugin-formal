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
    ->ensures(fn ($result, $a, $b) => $result === $a - $b)
    ->discover();
```

Closures are parsed symbolically from their source file and are never executed.
The parameter names must match the exact method signature. `$result` is the
reserved result reference and is only in scope for `Ensures` clauses.

## PHP attributes (optional)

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

Attributes are optional; no attribute is required to use the model-only path. `MethodContractDiscovery` resolves the exact source
method through `nikic/php-parser`, validates the `int`/`bool` parameter and
return types, and maps every parameter, result reference and clause expression
back to a `file:line:column` source span. Attribute condition strings must be
plain string literals; escapes and interpolation are rejected rather than
approximated.

If a method has both Pest and attribute declarations, they must be equivalent.
Identical duplicate clauses within one source are collapsed while keeping the
first source span, so a repeated constraint does not falsely conflict with a
single equivalent declaration. Equivalent clauses are represented once with
the shared contract fingerprint;
conflicting declarations throw `ConflictingContractDeclaration` and show both
source locations. Declarations with unsupported types, unknown references or
reserved names fail closed with a `ParseException` carrying a source span.

The standalone [`examples/ledger/`](../examples/ledger/) project combines
attribute contracts over mapped value objects with a Pest `contract()` helper
on integer transfer limits.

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
evidence). Postconditions that constrain `$result` need an explicit result model
(`$result === <expression>`); explicit method result models are unsupported in
1.0 and fail closed as `unsupported` (or keep the underlying Lean failure
status) rather than becoming method `proven`. `propertyProof()` is `@internal`
for self-verification reporting-policy samples, reports typed property proof
evidence only, and is not method-contract evidence: typed-property and other
model-only proofs cannot make `ContractReport::isSuccessful()` true or
`assertPassed()` succeed on their own.
