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
