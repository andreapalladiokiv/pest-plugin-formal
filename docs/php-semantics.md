# PHP 8.4 arithmetic boundary

Pest Formal's expression model uses unbounded mathematical integers. PHP 8.4
on the declared 64-bit target does not: its native signed integers are
`-9223372036854775808 .. 9223372036854775807`, overflowing arithmetic becomes
a `float`, and strict typing turns some of those promotions into `TypeError`
rather than checked integers.

The executable reference fixture is `fixtures/php-semantics`:

```bash
php fixtures/php-semantics/observe.php
```

It runs a typed subtraction method, an overflowing average calculation and
`intdiv` boundary cases in the real runtime. For example,
`subtract(PHP_INT_MIN, 1): int` throws `TypeError` because the subtraction
promotes to `float`, and `intdiv($a + $b, 2)` for `PHP_INT_MAX` throws
`TypeError` even though the mathematical average fits in `int`. Division by
zero throws `DivisionByZeroError`; `intdiv(PHP_INT_MIN, -1)` throws
`ArithmeticError`.

Automatic PHP source translation is **no-go** for 1.0. See
[ADR 0001](adr/0001-php-source-translation.md) for the declared target
platform, the considered restricted syntax, trusted components, fail-closed
behavior and the decision record.

## Formal Lean model (#19)

The same target bounds and outcomes are stated separately from mathematical
`Int` in `lean/Formal/PhpInt.lean` (built with `lake build Formal`):

- `Formal.PhpInt.intMin` and `intMax` are the signed 64-bit bounds.
- `add`, `sub` and `mul` return `.value v` only inside the bounds and
  `.overflow` otherwise; mathematical `Int` addition remains unbounded
  (`add_max_one_separate_from_math` states both facts side by side).
- `intDiv` returns `.divisionByZero` for a zero divisor,
  `.arithmeticError` for `PHP_INT_MIN / -1`, and `.value (Int.tdiv a b)` with
  truncation toward zero for safe operands.
- Theorems state the exact value/overflow characterisations
  (`add_value_iff`, `add_overflow_iff`, `mul_value_iff`,
  `mul_overflow_iff`), safe-divisor characterisation
  (`intDiv_value_of_safe`) and concrete boundary outcomes at both signed
  bounds.

The PHP-side counterpart is `Pest\Formal\Arithmetic\PhpArithmeticModel`,
whose `evaluate(ArithmeticOperation, int, int)` returns an explicit
`PhpArithmeticOutcome` (`value`, `overflow`, `division_by_zero`,
`arithmetic_error`) using arbitrary-precision decimal arithmetic rather than
native overflow. It is bound to `PhpTargetPlatform`; unsupported PHP series,
word sizes, bounds or non-strict typing are rejected instead of approximated.

`fixtures/php-semantics/arithmetic-probe.php` runs real native PHP 8.4
expressions in a subprocess and reports value, runtime type, exception class
and the observed PHP version/word size. `tests/Feature/IntegerSemanticsTest.php`
compares the model against that process for addition, subtraction,
multiplication and `intdiv`, covering both signed bounds, zero divisors,
`PHP_INT_MIN / -1` and negative truncation, and verifies the Lean theorems.

## Range and divisor safety obligations (#20)

`Pest\Formal\Arithmetic\ArithmeticSafetyObligationGenerator` turns an
explicit integer `ArithmeticExpression` plus Boolean model preconditions into
**separate** Lean obligations:

- one **range** obligation for every intermediate `+`, `-` and `*` result,
  proving `-9223372036854775808 ≤ intermediate ≤ 9223372036854775807`;
- one **valid_divisor** obligation for every `intdiv`, proving the divisor is
  non-zero and the `PHP_INT_MIN / -1` exceptional pair is excluded.

Each obligation is written to its own isolated Lean module and verified
independently by `ArithmeticSafetyVerifier`, so one missing precondition does
not mask the others. Generated declarations are deterministic, hygienic and
checked with `omega`; an unproved obligation is reported as failed/unknown,
never as a counterexample.

Before any range or divisor obligation is accepted, the verifier runs the same
precondition satisfiability check used by typed property proofs: a verified
contradiction probe reports `contradictory_assumptions` (so an impossible
precondition such as `0 < $a && $a < 0` cannot make `a * b` obligations pass
vacuously), a healthy probe tactic failure requires a concrete satisfying
assignment rechecked by `DeclaredSemantics`, an undecided precondition reports
`satisfiability_unknown`, and probe toolchain/process failures propagate as
failures. `ContractEvidenceReporter::arithmeticSafety()` therefore does not
report such a report as `proven`.

### The naive average example

The expression `intdiv(($a + $b), 2)` has a mathematical average that fits in
`signed 64-bit` for `a = b = PHP_INT_MAX` (`PHP_INT_MAX`), yet the intermediate
`$a + $b` overflows to `float` first and PHP 8.4 then raises `TypeError` in
`intdiv()`. The mathematical result fitting says nothing about intermediate
safety.

The model-only specification therefore needs preconditions bounding both
inputs, for example:

```php
use Pest\Formal\Arithmetic\ArithmeticBinary;
use Pest\Formal\Arithmetic\ArithmeticLiteral;
use Pest\Formal\Arithmetic\ArithmeticOperation;
use Pest\Formal\Arithmetic\ArithmeticSafetySpecification;
use Pest\Formal\Arithmetic\ArithmeticSafetyVerifier;
use Pest\Formal\Arithmetic\ArithmeticVariable;

$expression = new ArithmeticBinary(
    ArithmeticOperation::IntDiv,
    new ArithmeticBinary(
        ArithmeticOperation::Add,
        new ArithmeticVariable('a'),
        new ArithmeticVariable('b'),
    ),
    new ArithmeticLiteral(2),
);
```

With a parsed model precondition such as
`0 <= $a && $a <= 4611686018427387903 && 0 <= $b && $b <= 4611686018427387903`
the range obligation for `$a + $b` and the divisor obligation for `2` both pass.
Without the upper bound, the range obligation fails while the literal divisor
obligation still succeeds. `tests/Feature/ArithmeticSafetyTest.php` checks both
cases against real Lean and confirms the PHP `TypeError` observation.

### Bounded multiplication ranges

The range obligation for variable multiplication cannot be discharged by
`omega` alone because that tactic is linear. For direct interval constraints in
a conjunction precondition (`0 <= $a`, `$a <= A`, `0 <= $b`, `$b <= B`, and
strict/equality variants), the generator derives bounded intervals and emits
an explicit proof using `Int.mul_le_mul_of_nonneg_right`,
`Int.mul_le_mul_of_nonneg_left` and `Int.le_trans` for bounded non-negative
factors. Unsupported nonlinear intervals (for example unbounded or negative
factors) fall back to `omega` and therefore fail closed rather than being
reported as proven. `examples/checkout` exercises this with
`intdiv(($subtotalMinor * $percentBasisPoints), 10000)` and the corresponding
PHP overflow at `PHP_INT_MAX * 10000`.

### Model-only reporting

Arithmetic safety obligations are explicit model evidence, not translated PHP
source. `ContractEvidenceReporter::arithmeticSafety()` records
`modelOnly: true`, the obligation counts and the source-extraction status. When
source extraction is unavailable (or rejected/experimental under the ADR 0001
no-go decision), the evidence still reports the verified model-only
obligations and never claims a proof about extracted PHP source. This is
explicit arithmetic-expression safety evidence, not a method-contract
postcondition proof; method-contract `modelProof()` evidence is only
`specification_consistent` and never method `proven` (see
[evidence.md](evidence.md)).

## Differential suite (#21)

`Pest\Formal\Arithmetic\ArithmeticDifferentialSuite` compares the formal
`PhpArithmeticModel` with a real PHP 8.4 process over deterministic boundary
inputs. It uses the same `ArithmeticEdgeCases` values in fixed order:
`PHP_INT_MIN`, `PHP_INT_MIN + 1`, `-2`, `-1`, `0`, `1`, `2`,
`PHP_INT_MAX - 1`, `PHP_INT_MAX`. The Cartesian product of those values is
tested for `add`, `subtract`, `multiply` and `intdiv` in that order (324
deterministic cases).

Each observation comes from `fixtures/php-semantics/arithmetic-probe.php` in a
separate PHP process and records the PHP version, word size, signed bounds,
runtime value/type or exception class/message. Comparison checks:

- in-range outcomes: exact decimal value and runtime type `int`;
- overflow outcomes: PHP runtime type `float` (the rounded float value is
  retained in the observation, not compared as a mathematical integer);
- zero divisors: exception class `DivisionByZeroError`;
- `PHP_INT_MIN / -1`: exception class `ArithmeticError`;
- observer target metadata against `PhpTargetPlatform`.

A clean suite run is sampled runtime agreement, not a proof. Divergences are
retained as `ArithmeticDiscrepancy` objects (case, expected outcome, observed
observation, reason) and `ArithmeticDifferentialReport::saveDiscrepancies()`
writes a versioned JSON file containing both the rich discrepancy records and a
`replayCases` array. The file is directly replayable by the probe:

```bash
php fixtures/php-semantics/arithmetic-probe.php discrepancies.json
```

`ArithmeticDifferentialReport::replayCommand($file)` prints the equivalent
shell command and `ArithmeticDifferentialSuite::replay($discrepancy)` runs a
single discrepancy again.

### CI mutants and excluded arithmetic

`fixtures/php-semantics/differential.php` is the CI entry point
(`ARITHMETIC_MUTANT=none|rounding|bound`). The `integer-differential` CI job
requires the real model to report `324 cases, 324 matched, 0 discrepancies`,
then requires two deliberate mutants to fail with replayable discrepancies:

- `RoundingDivisionModel` rounds negative non-divisible `intdiv` quotients
  toward `-infinity` instead of PHP's truncation toward zero;
- `BoundMutationModel` treats results equal to `PHP_INT_MAX` as overflow even
  though they are inside the signed 64-bit range.

`ArithmeticDifferentialSuite::EXCLUDED_ARITHMETIC` and this document record the
excluded arithmetic: floating-point operators including `/` (float results,
rounding, NaN/INF), modulo `%` and its `PHP_INT_MIN % -1` special case,
exponentiation `**`, bitwise operators/shifts, increment/decrement and compound
assignments, casts, numeric-string coercion and non-strict typing,
arbitrary-precision extensions (bcmath/gmp), and userland overflow checks.
The exact rounded decimal value of an overflow promotion to float is recorded
but not modelled or compared.

