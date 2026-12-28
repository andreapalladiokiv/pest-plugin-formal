# Contract evidence and source failure reporting

`Pest\Formal\Report\ContractEvidenceReporter` records what contract evidence
established (or why it failed). Every `ContractEvidence` item names the method,
contract fingerprint and clauses, PHP source location, assumptions and evidence
kind; `ContractEvidence::describe()` formats them for failures.

## Evidence kinds

The three kinds are deliberately separate and never collapse into one proof
claim:

| Kind | Meaning | Can it prove a universal contract? |
| --- | --- | --- |
| `model_proof` | Lean checked a named obligation over the typed model (`PropertyVerifier` / declared assumptions), mapped to the contract. | Only for typed property proofs (`@internal propertyProof()`) when `status = proven` and no experimental flag is set; typed property evidence is not method-contract evidence and never makes `ContractReport::isSuccessful()` true on its own. Method-contract `modelProof()` evidence is at most `specification_consistent`, is not successful and never claims a PHP method body or result was verified. |
| `translated_obligation` | A prototype source-extracted expression is submitted to the translation boundary. | **No while ADR 0001 says no-go**: reported as `unsupported` with `experimental = true`, even if a hypothetical verifier result is supplied. If a future approved translation is injected explicitly, `proven` additionally requires the extracted source target/file/fingerprint and bindings/types to correspond to the contract (and current source when supplied) and the verified declaration and proposition to match the expected generated obligation. |
| `sampled_php_check` | Concrete PHP calls on supplied sample inputs pass the `Requires` and `Ensures` clauses. | No: passing samples remain `unknown` evidence and are labelled as not a universal proof. |

Model evidence displays assumptions from the contract's `Requires` clauses, the
property's own assumption expression, and any explicit model assumptions.

`modelProof()` validates that the property bindings and types correspond to the
contract parameters and result (a property binding not named like a method
parameter is the result model binding when `Ensures` calls the method for its
result), the property assumption includes every contract `Requires` clause and
introduces only `Requires` clauses (contract `Ensures` clauses are never
accepted as assumptions), the property conclusion canonically corresponds to
the contract `Ensures` clauses, the verification result passes the strengthened
`isVerified()` invariants, and its declaration and expected proposition match
the property's generated obligation; malformed, unrelated or mismatched
properties and results are reported as `invalid_specification`.
However, a model-only obligation cannot link the PHP method body to the
returned value, so method-contract evidence never claims `proven`:

- A verified `Requires -> Ensures` property whose postcondition does **not**
  name the result by calling the method is reported as
  `specification_consistent` with
  `details.claim = specification_consistency`, `details.methodVerified = false`,
  `details.resultModel = unsupported` and `details.resultConstrained = false`.
  It means only that the contract's `Requires` imply its `Ensures` over the
  typed model; it is **not** evidence about the PHP method body or returned
  value, `isSuccessful()` is false and the report entry stays `passed = false`.
- A postcondition that names the result by calling the method requires an
  explicit result model in the model property. Method result models are
  unsupported in 1.0: a verified property for a result-dependent postcondition
  is reported as `unsupported` with `details.resultConstrained = true` and
  `details.resultModel = unsupported`. An underlying Lean failure keeps its
  fail-closed status (`unknown`, `timeout`, `unsupported` or
  `invalid_specification`) and never becomes successful.
- `propertyProof()` is `@internal` and reports a verified typed property
  obligation only (used by the self-verification reporting-policy
  conformance). It may return `proven` for the property, with
  `details.claim = typed_property` and `details.methodVerified = false`, and
  still makes no claim about the PHP method body or return value. It is not
  method-contract evidence and cannot make a `ContractReport` successful on
  its own.

The proof-claims audit and adversarial fixtures are in
[proof-audit.md](proof-audit.md). Arithmetic range/divisor safety reports use the
`model_proof` kind with `details.modelOnly = true`; `arithmeticSafety()` also
requires the verified report's specification (name, bindings, expression and
precondition) and every obligation result to match the supplied explicit
specification, and records the source-extraction status: when extraction is
unavailable or rejected, the model-only safety evidence is still reported and
never upgraded to a source proof (see [php-semantics.md](php-semantics.md)).
It is explicit arithmetic-expression safety evidence, not a method-contract
postcondition proof.
Sampled checks evaluate preconditions and postconditions with
`DeclaredSemantics` (unbounded mathematical integers, never PHP floating point)
and execute the real PHP callable separately. Parameters and results may be
`int`, `bool`, unit/backed enum cases (strict case identity) or explicitly
mapped immutable value objects. For instance methods the receiver `$this` is
also generated and evaluated: enum methods generate enum cases, mapped
value-object receivers are built through the mapping constructor/factory, and
other receivers use reflected class fields (private fields included). The
receiver is normalized into the sample under the `$this` assignment key and
evaluated as `ThisExpression`; a deliberate `Exception` receiver construction
refusal discards and counts the input like a parameter refusal (a PHP `Error`
fails as `php_error`). Non-readonly `$this->field` reads in
`Ensures` are refused at discovery, domain validation/PHPStan and at runtime
before samples run; only `readonly` fields are allowed there (Remember/Later is
not implemented). Static methods have no receiver. Mapped value-object samples are normalized to
structural values, constructed through the mapping constructor/factory for the
real call, and read back through mapped properties/accessor methods for the
result; deliberate `Exception` constructor/factory refusals discard that input
as a counted `Discarded input: ... constructor/factory for ... refused: ...`
entry, while PHP `Error`s (`TypeError`, undefined functions and other broken
constructor/factory failures) are reported as `php_error` failures. Conditions read mapped fields of parameters and results (including
nested fields and `$this->method(...)->field` call notation), and literal constant
multiplication is evaluated with the same restriction as parser/domain
contracts; non-literal products are rejected fail-closed.

`checkContract()` is the Pest API that assembles input generation,
`sampledPhpCheck()` and `WitnessMinimizer` into a normal Pest test. It counts as
`sampled_php_check` evidence in `ContractReport`, reports the seed and number
of inputs, and never claims a universal proof. For instance methods it shows
the receiver in failures (`details.failure.receiver` and `$this` in printable
assignments), includes receiver fields in minimization (`original` /
`minimized` values under `$this`), and shrinks them as part of the input; enum
receivers show the case name and mapped receivers show readable fields. Static
methods need no receiver. A contract without `Ensures`
is refused (`ContractCheckRefused`); fewer than eight checked inputs (including
zero) fail with a "Too few inputs" diagnostic as `unsupported` rather than
passing silently unless a finite boolean/enum/bounded-integer domain from
`Requires` was exhaustively tried; constructor/factory refusals on classes or
constructors without `#[Invariant]`/`#[Requires]` trigger a deterministic
halving search over each integer field with accepted and refused values,
keeping other fields at accepted values and trying both ends, then adding the
last accepted/first refused values and accepted-value neighbours to the checked
inputs (at most 64 constructor calls per end, about 63 from `PHP_INT_MAX`; only
edges of one continuous range are found, so a constructor accepting only
even numbers needs an attribute, and attribute-stated bounds are used as they are
without a search; `details.boundSearch` records calls and boundaries);
exceptions, PHP `Error`s from construction and wrong result types (such as a
`float` after overflow) are failures. Value-object and nested fields receive the same
integer boundaries (`PHP_INT_MIN`/`PHP_INT_MAX` and contract literals) as
scalars. A failing
run is minimized while preserving the same failure and shows the smallest
failing input, actual result, failed condition and its condition/attribute
source location (the method declaration remains the evidence failure location).

Conditions in `Ensures` may call the contract method again with other arguments
(`$this->add($a, $b) === $this->add($b, $a)`, `$this->fee($a) <= $this->fee($a + 1)`,
nested `$this->normalize($this->normalize($x)) === $this->normalize($x)`). The canonical self-call still
denotes the returned value without reinvoking the method; other-argument calls
run the real PHP callable again. Sampled evidence records every call's
arguments and result (or error) in `details.failure.calls` / `details.discarded`
and includes them in failure summaries and `describe()`. If an extra call's
arguments do not satisfy `Requires`, the whole input is discarded; discarded
inputs are counted in `details.discardedSamples` and shown as `Discarded:` /
`Discarded input:` lines. `modelProof()` fails closed as `unsupported` when a
contract contains such calls, because extra method calls have no translation to
Lean. It also fails closed for mapped value-object contract types/field access
(`reason = unsupported_value_object_in_condition`) and for conditions that
use the receiver `$this` (`reason = unsupported_receiver_in_condition`): value
objects and receivers are checked only by running the method through
`checkContract()`. Integer literal
multiplication in scalar contracts is translated to Lean as linear arithmetic
and proved by `omega`; non-literal multiplication is rejected before either
path runs.

## Failures map to PHP source

```php
$reporter = new Pest\Formal\Report\ContractEvidenceReporter;

$evidence = $reporter->sampledPhpCheck(
    $contract,
    fn (int $a, int $b): int => $a + $b, // changed implementation
    [['a' => 5, 'b' => 3]],
);

$report = (new Pest\Formal\Report\ContractReport($contract))->add($evidence);
$report->assertPassed(); // throws ContractCheckFailed with full evidence
```

A failing evidence item's message includes:

- `Method:` the fully qualified `Class::method`,
- `Contract:` the shared contract fingerprint and `Requires`/`Ensures` clauses,
- `Source:` the PHP file and `file:line:column` span,
- `Assumptions:` the contract preconditions and any extra declared assumptions,
- `Failure location:` the mapped PHP source span (for sampled failures the
  method declaration, for extraction rejections the exact offending AST node),
- `Samples:` checked/passed/failed/skipped counters for sampled checks,
- `Inputs:`, `Discarded:`, `Seed:` and `Calls:` fields for generated/seeded
  checks, discarded inputs (including receiver construction refusals) and every
  canonical/extra method call; failures also name the receiver (`receiver ...`),
- `Failed condition location:` the attribute/clause location where a condition
  failed.

`ContractCheckFailed` is an assertion failure whose message is the failed
evidence report, so Pest output shows the same fields. When a report contains
failed evidence, `ContractCheckFailed::$evidence` is that first failed item and
the message is its full description. `ContractReport` keeps items by kind
(`evidenceOf(...)`) so model evidence, translated obligations and sampled PHP
checks stay distinguishable in one report. Only `proven` model evidence
and passing sampled checks satisfy `ContractEvidence::isSuccessful()`;
`specification_consistent` is a non-proof, non-passing status. A `ContractReport`
is successful only when it has at least one successful method-contract evidence
item and no failed evidence: typed property proofs (`details.claim =
typed_property`) and other model-only evidence (`details.modelOnly = true`)
cannot make a report successful on their own, and `assertPassed()` fails closed
when only such evidence is present. In that incomplete-report case
`firstFailure()` remains `null` (there is no failed evidence item),
`ContractCheckFailed::$evidence` is `null`, and the message states that the
report has no evidence about the method itself and names what can provide it
(for example a passing `ContractEvidenceReporter::sampledPhpCheck()` or an
approved translated method-contract obligation) instead of presenting a
successful property or model-only item as the failure.

## Changing a method body without editing the contract

`MethodSource` records file, signature and body hashes. When a body changes:

- `MethodSource::changesFrom($old)` reports `bodyChanged=yes` and a new method
  fingerprint while the contract clauses/fingerprint stay unchanged;
- `sampledPhpCheck(..., currentSource: $newSource)` refuses to keep using the
  old contract silently and returns explicit `unsupported` evidence containing
  the `sourceChange` details, pointing at the current PHP source location;
- or, if the changed implementation is evaluated directly with the unchanged
  contract, the sampled check returns `refuted` and reports the changed result
  with the same method, contract, assumptions and PHP source location.

Neither path reports a successful proof. Unvalidated source translation always
remains experimental; see [source-extraction.md](source-extraction.md) and
[ADR 0001](adr/0001-php-source-translation.md).

## Limits of sampled checks

- The method must be free of side effects: it is called many times, including
  again for extra calls inside `Ensures` conditions.
- A contract that repeats the method's body repeats its mistakes; conditions
  simpler than the code find more.
- Finite sampled evidence is a test, not a proof. Proving the method's body is
  out of scope (ADR 0001); `modelProof()` refuses extra-call conditions.
