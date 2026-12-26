# Source extraction boundary and explicit model adapters

ADR 0001 records that automatic translation of PHP method bodies is **no-go**
in 1.0. Issue #17 nevertheless exercises that boundary on typed straight-line
methods:

- `Pest\Formal\Source\StraightLineMethodExtractor` resolves the exact source
  method through `nikic/php-parser` without executing it.
- `Pest\Formal\Source\MethodSource` records the file identity (path and
  content hash), canonical method signature, raw body hash, class modifiers,
  class/method attributes and the full method declaration inside a combined
  method fingerprint. `MethodSource::changesFrom()` reports file, signature and
  body changes separately, and the combined fingerprint also changes when
  modifiers, attributes/contracts or declarations change, so staleness checks
  fail closed on any recorded source change.
- Unsupported constructs fail closed with `file:line:column`. Rejections cover
  side effects and mutations, dynamic and ordinary calls, unsupported control
  flow (`if`, loops, `match`, `try`/`catch`, `throw`, `goto`), casts, loose
  comparisons, property access, unsupported operators/types, non-final classes,
  extracted expressions whose inferred type differs from the declared return
  type (`unsupported_return_type`) and missing `declare(strict_types=1)`.
- A supported straight-line `return` expression is parsed into the typed model
  for prototype inspection only. Because translation is not approved, the
  result has `isProofEligible() === false`, `isExperimental() === true` and
  never generates Lean obligations or proof claims.

Rejection tests live in `tests/Feature/SourceExtractionTest.php` against
`fixtures/source-extraction/` and assert exact AST line numbers.

## Explicit model adapter

When a proof obligation is still wanted, use an explicit model adapter instead
of treating extracted source as proof evidence. `MethodModelAdapter` is the
boundary; `SubtractionModelAdapter` is the reviewed example for the typed
subtraction signature:

```php
$source = Pest\Formal\Source\MethodSource::resolve(Subtraction::class, 'sub');
$contract = (new Pest\Formal\Source\SubtractionModelAdapter)->adapt($source);
```

The adapter reads the recorded source identity and signature, never the method
body, and returns the shared `MethodContract` representation with
`ContractSource::ModelAdapter`: requires `0 <= b`, ensures
`$this->sub($a, $b) === $a - $b`. It rejects a different method name, incompatible signature
or a changed signature; a body-only change leaves the model contract intact
while the source fingerprint changes.

See [evidence.md](evidence.md) for contract evidence reporting, source-mapped
failures and the changed-body demonstration.
