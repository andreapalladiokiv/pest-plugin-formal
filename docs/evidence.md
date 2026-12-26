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
and execute the real PHP callable separately.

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
- `Samples:` checked/passed/failed/skipped counters for sampled checks.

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
