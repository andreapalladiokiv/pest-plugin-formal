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

## Satisfying-assignment search and supplied assignments

When the contradiction probe neither proves the assumptions contradictory nor
decides their satisfiability, the verifier runs a deterministic, bounded
concrete search for one assignment satisfying the assumptions. Every result
from search is rechecked by `DeclaredSemantics`; exhausting the deterministic
candidate set or assignment budget returns no witness, never unsatisfiability.

The search improves on plain depth-first enumeration in three ways:

- **Equality derivation:** integer variables defined by linear equalities are
  derived from the remaining variables instead of being enumerated
  independently. For example, `gross === $net + 30 + 7` derives `gross` from
  `$net`, so candidates such as `$net = 1000` produce the derived value
  `gross = 1037` even when `1037` is not a literal candidate. Both equality
  orientations and general affine equalities with a unit coefficient are
  supported; cyclic or non-unit definitions are left to search.
- **Inequality bound propagation:** integer linear conjuncts of the
  assumption are propagated as interval bounds through chains of variables and
  offsets. For example `0 < $a && $a < $b && $b < $c` propagates `a >= 1`,
  `b >= 2`, `c >= 3`, and `1000 <= $a && $a + 500 <= $b` propagates
  `1500 <= b` from `a >= 1000`. Propagated bounds prune
  candidates to the feasible interval and place the tight lower-bound tuple
  among the first synchronized candidate ranks. Candidate tuples that violate
  a linear conjunct are pruned cheaply before the authoritative
  `DeclaredSemantics` recheck.
- **Balanced candidate ordering:** instead of holding early variables at their
  first candidate until the budget runs out, the search visits synchronized
  candidate ranks, single-variable sweeps and diagonal tuples ordered by total
  candidate rank. For five positive variables it reaches `(1, 1, 1, 1, 1)`
  immediately rather than burning the budget on assignments with `a = 0`.
- **Supplied assignment candidate:** `PropertySpecification::satisfiedBy()`,
  `ProofDefinition::satisfiedBy()` and `PendingProof::satisfiedBy()` accept an
  optional assignment map, for example
  `->satisfiedBy(['net' => 1000, 'gross' => 1037])`. When supplied, the
  assignment is rechecked by `DeclaredSemantics` before Lean or bounded search.
  A valid assignment still has to satisfy the assumptions and is only accepted
  after that recheck. An invalid assignment fails the check closed as
  `invalid_statement` and its message shows both the supplied assignment and
  the reason: it does not satisfy the assumptions, is missing a variable,
  contains an unknown variable, has a value of the wrong type, or uses
  unnamed/positional keys instead of values keyed by variable name. An invalid
  supplied assignment is never silently ignored and never falls back to the
  bounded search. A supplied assignment is not part of the property
  identity/fingerprint, so existing witnesses remain fresh.

```php
prove('net gross inequality')
    ->forAll(net: integer(), gross: integer())
    ->assuming(fn ($net, $gross) => 1000 <= $net && $gross === $net + 30 + 7)
    ->that(fn ($net, $gross) => $net < $gross)
    ->satisfiedBy(['net' => 1000, 'gross' => 1037]);
```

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
- `invalid_statement`: the property could not be generated or a supplied
  `->satisfiedBy([...])` assignment is invalid (non-satisfying, missing,
  unknown, wrong type, or not keyed by variable name); the message shows the
  assignment and reason, and no fallback search is run.
- `satisfiability_unknown`: the main implication verified, but the contradiction
  probe neither proved the assumptions contradictory nor produced a concrete
  satisfying assignment rechecked by `DeclaredSemantics`. This includes Lean
  tactic failure on an undecidable/unsupported contradiction form and bounded
  concrete search that did not find a witness. The result fails closed (never
  `verified`) and is not cached. The message lists next steps: supply a concrete
  satisfying assignment (typed properties support `->satisfiedBy([...])`),
  simplify the assumptions so the contradiction probe can decide them, or use
  the opt-in Z3 adapter in `Pest\Formal\Smt` to propose a model; every supplied
  or solver-proposed assignment is still rechecked by `DeclaredSemantics`. When
  bounded search (or another concrete model) finds a satisfying assignment, the
  main verified result is accepted; a probe process/toolchain failure is
  reported as `process_failure`/`timeout`/`missing_toolchain`, never as verified
  or cached as a proof. Contradictory or impossible assumptions (including the
  bounded Diophantine regression from #38 and arithmetic contradictions from
  #39) still never become `verified`.

The existing `TheoremVerifier` and axiom policy are used unchanged for both the
main obligation and the contradiction probe. The shared satisfiability helper
also distinguishes Lean tactic failure from source-elaboration or toolchain
failure.

## Outcomes and witnesses

Property results can be reported as `proven`, `refuted`, `unknown`, `timeout`,
`unsupported` or `invalid_specification`, with versioned portable witnesses for
refutations. See [witnesses.md](witnesses.md).
