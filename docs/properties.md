# Property proofs

The Pest API supports the typed property DSL shown in the README:

```php
use function Pest\Formal\integer;
use function Pest\Formal\prove;

prove('an accepted refund preserves the captured amount limit')
    ->forAll(
        captured: integer(),
        refunded: integer(),
        amount: integer(),
    )
    ->assuming(fn ($captured, $refunded, $amount) =>
        0 <= $refunded && $refunded <= $captured
        && 0 < $amount && $amount <= $captured - $refunded
    )
    ->that(fn ($captured, $refunded, $amount) =>
        $refunded + $amount <= $captured
    );
```

`assuming()` and `that()` closures are parsed from their source file with
`nikic/php-parser`; the closures are never called. Each closure must live on a
distinct source span (put one closure per line), otherwise parsing fails with an
ambiguous closure location diagnostic. Calls, mutations, casts, loose
comparisons, string/float literals and other implicit coercions are rejected with
a `file:line:column` diagnostic.

## Lean obligation generation

`Pest\Formal\Obligation\LeanObligationGenerator` compiles a parsed property into
a deterministic Lean 4 theorem. Integer variables become Lean `Int` binders
(unbounded mathematical integers) and Boolean variables become `Bool` binders.
User variable names are never emitted verbatim as Lean identifiers: each gets a
deterministic index-prefixed, sanitized binder such as `v0_captured`, preventing
collisions with Lean keywords or user names that look like generated names.

The theorem proposition is fully parenthesized and deterministically formatted;
the proof script introduces the variables and closes supported goals with sound
propositional simplification (`try simp_all`) followed by `omega` (and enum
case splits for finite domains). Reviewed fixture output lives under
`tests/Fixtures/obligations/`.

Empty finite enum domains (an enum declaring no cases) are rejected as
`invalid_statement`/`invalid_specification` before Lean rather than vacuously
proving a universal implication over an uninhabited Lean type.

Generated property proofs use a temporary Lean project pinned to the package's
`lean-toolchain`. Passing `->in($directory)` on a property proof selects the base
directory for that temporary project; it does not modify an existing project.

## Outcomes

- `verified`: Lean checked the implication and the axiom policy passed.
- `contradictory_assumptions`: a separate Lean contradiction probe proved that
  no assignment satisfies the assumptions, including Boolean/literal
  contradictions simplified by `try simp_all`. The implication is vacuously
  true, so it is flagged instead of being reported as a useful verified property.
- `proof_failed`: Lean's tactic could not prove the main obligation (or Lean
  reported a genuine tactic failure). This is only a failed proof attempt; no
  counterexample or refuting assignment is produced. Generated Lean source that
  does not compile is reported as `elaboration_failed`, not `proof_failed`.
- `satisfiability_unknown`: the main implication verified, but the contradiction
  probe neither proved the assumptions contradictory nor produced a concrete
  satisfying assignment rechecked by `DeclaredSemantics`. This includes Lean
  tactic failure on an undecidable/unsupported contradiction form and bounded
  concrete search that did not find a witness. The result fails closed (never
  `verified`) and is not cached. When bounded search (or another concrete model)
  finds a satisfying assignment, `DeclaredSemantics` rechecks it and the main
  verified result is accepted; a probe process/toolchain failure is reported as
  `process_failure`/`timeout`/`missing_toolchain`, never as verified or cached
  as a proof.

The existing `TheoremVerifier` and axiom policy are used unchanged for both the
main obligation and the contradiction probe. The shared satisfiability helper
also distinguishes Lean tactic failure from source-elaboration or toolchain
failure.

## Outcomes and witnesses

Property results can be reported as `proven`, `refuted`, `unknown`, `timeout`,
`unsupported` or `invalid_specification`, with versioned portable witnesses for
refutations. See [witnesses.md](witnesses.md).
