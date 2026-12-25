# Verification outcomes and portable witnesses

Pest Formal separates proof, search and concrete execution with seven outcome
statuses in `Pest\Formal\Verification\VerificationOutcomeStatus`:

| Status | Meaning |
| --- | --- |
| `proven` | Universal proof evidence was checked (Lean + axiom policy). |
| `specification_consistent` | Only contract specification consistency was established (`Requires` imply `Ensures` over the typed model); never `proven`, never a PHP method proof, and not a successful method-contract verdict (`isSuccessful()`/report `passed` remain false). |
| `refuted` | A concrete witness replayed as a violation of the declared semantics. |
| `unknown` | Neither proof nor refutation was established (for example a failed tactic or exhausted bounded search). |
| `timeout` | A verification or search step hit its explicit timeout. |
| `unsupported` | Required tooling/syntax/backend is unavailable; never a proof or refutation. |
| `invalid_specification` | The declaration/proposition is invalid, mismatched, contradictory or depends on disallowed axioms. |

`VerificationOutcome` carries the status, optional property identity, optional
witness (only for `refuted`) and message/details. A `refuted` outcome cannot be
constructed without a witness, and a witness for a different property is
rejected as stale. `VerificationOutcome::fromVerificationResult()` maps the
existing Lean `VerificationStatus` values; in particular `proof_failed` becomes
`unknown`, timeouts stay `timeout`, and a missing toolchain is `unsupported`.

## Portable witness format, version 1

`Pest\Formal\Witness\Witness` serializes a counterexample as deterministic JSON:

```json
{
  "format": "pest-formal-witness",
  "version": 1,
  "property": {
    "name": "off by one",
    "fingerprint": "<sha256 of name + typed bindings + assumption + conclusion>",
    "algorithm": "sha256-v1",
    "bindings": [{"name": "x", "type": "integer"}, {"name": "flag", "type": "boolean"}]
  },
  "semantics": {
    "name": "pest-formal.unbounded-integers",
    "version": 1
  },
  "assignments": [
    {"name": "x", "type": "integer", "value": "3"},
    {"name": "flag", "type": "boolean", "value": true}
  ],
  "reproducibility": {
    "generator": "bounded-search",
    "targetPlatform": "php-8.4-64bit",
    "solverVersion": null,
    "seed": 42,
    "options": {"maxAssignments": 100000}
  }
}
```

- **Property identity**: the property name, the ordered list of typed bindings
  and a fingerprint over the typed bindings and canonical assumption/conclusion
  AST. Editing the property makes old witnesses stale; the stored bindings let
  standalone parsing reject missing, unknown or mistyped assignments.
- **Typed assignments**: every assignment names its variable and `integer`,
  `boolean` or `enum` type. Integers are canonical decimal JSON strings decoded
  without floating point, so `PHP_INT_MIN`, `PHP_INT_MAX` and values above
  `2^53` round-trip losslessly. Values outside the signed 64-bit PHP range,
  numeric JSON numbers, floats and non-canonical forms such as `-0` or `01`
  are rejected rather than rounded. Enum assignments are versioned objects
  naming `format: pest-formal-enum-case`, `version: 1`, the enum class and the
  concrete case (`{"name":"mode","type":"enum","value":{"format":"pest-formal-enum-case","version":1,"enumClass":"App\\Mode","case":"Live"}}`),
  so backed and unbacked enums round-trip without relying on backing scalars;
  text/JSON replay output displays enum values as `App\Mode::Live`.
- **Semantics**: names the declared unbounded-integer semantics and version.
  A witness with a different semantics identity/version is stale.
- **Reproducibility metadata**: required `generator` and `targetPlatform` plus
  optional pinned `solverVersion`, `seed` and scalar `options`.

`Witness::fromJson($json, $property)` rejects missing fields, malformed JSON,
duplicate/unknown assignments, wrong types and stale property/semantics
identity (`StaleWitnessException` extends `InvalidWitnessException`).
`Witness::assertMatches($property)` performs the same freshness and
completeness check for an already-parsed witness.

Counterexample search produces these witnesses; see
[counterexamples.md](counterexamples.md) for bounded search limits and the
opt-in Z3 adapter.
