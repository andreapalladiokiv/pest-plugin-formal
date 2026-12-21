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

