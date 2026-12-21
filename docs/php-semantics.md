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

### Model-only reporting

Arithmetic safety obligations are explicit model evidence, not translated PHP
source. `ContractEvidenceReporter::arithmeticSafety()` records
`modelOnly: true`, the obligation counts and the source-extraction status. When
source extraction is unavailable (or rejected/experimental under the ADR 0001
no-go decision), the evidence still reports the verified model-only
obligations and never claims a proof about extracted PHP source.

