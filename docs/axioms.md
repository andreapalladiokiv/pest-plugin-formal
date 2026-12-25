# Axiom policy

A successful Lean build does not prove that the requested theorem exists, is a
theorem, states the expected proposition, or avoids unfinished proofs. Pest
Formal verifies all of these after building the module.

## Allowed axioms

The default allowlist is the three axioms Lean's classical standard library
may use:

- `propext`
- `Classical.choice`
- `Quot.sound`

Pest Formal asks Lean for the transitive axiom dependencies of the requested
declaration using `Lean.collectAxioms`, so a dependency introduced through a
helper theorem is checked as well.

`sorryAx` is always rejected, even if a caller tries to add it to an allowlist.
A theorem that uses `sorry` directly or through another declaration is therefore
never reported as verified.

Any other axiom, including a user-declared `axiom`, is rejected unless the
caller supplies an explicit policy that includes it:

```php
use Pest\Formal\Verification\AxiomPolicy;

$policy = new AxiomPolicy([
    ...AxiomPolicy::STANDARD_AXIOMS,
    'MyProject.myTrustedAxiom',
]);
```

An explicitly allowlisted custom axiom is still reported in the inspection's
axiom list. The default policy is intentionally narrow.

## Other rejection reasons

The verifier also rejects:

- missing declarations,
- declarations that are not theorems (for example `def` or `axiom`),
- expected propositions that cannot be elaborated,
- theorem statements that do not definitionally match the expected proposition,
- missing toolchains, timeouts, and elaboration failures.

Diagnostics preserve the Lean source location (`file:line:column`) whenever Lean
reports one.
