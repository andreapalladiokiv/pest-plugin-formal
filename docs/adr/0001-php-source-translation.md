# ADR 0001: Restricted PHP source translation

- Status: Accepted
- Date: 2026-12-21
- Issue: #11
- Decision: **NO-GO** for automatic translation of PHP method bodies in 1.0.

## Context

Pest Formal proves properties about a small typed expression language over
unbounded mathematical integers (`Int`). Users asked whether a property could
be reported about an existing PHP method by translating its source into that
model. A translated proof is only meaningful if the translation preserves the
observable behavior of the declared PHP target, including where PHP differs
from mathematical integers.

## Declared target platform

The only declared target is **PHP 8.4 CLI, 64-bit, x86-64 Linux, with
`declare(strict_types=1)`**. `Pest\Formal\Source\PhpTargetPlatform` records the
platform and refuses other PHP series, integer widths, ranges or non-strict
typing.

- Native `int` is signed two's-complement 64-bit:
  `PHP_INT_MIN = -9223372036854775808` and
  `PHP_INT_MAX = 9223372036854775807`. `PHP_INT_SIZE` is `8` bytes.
- Integer `+`, `-` and `*` do not wrap on overflow. PHP promotes the result to
  a `float` (`PHP_INT_MIN - 1` becomes `-9.2233720368547758E+18`,
  `PHP_INT_MAX + 1` becomes `9.2233720368547758E+18`). The float cannot
  represent every 64-bit integer exactly, so information is lost.
- `intdiv()` requires native integers. `intdiv(PHP_INT_MIN, -1)` throws
  `ArithmeticError` ("Division of PHP_INT_MIN by -1 is not an integer") and
  division by zero throws `DivisionByZeroError`. PHP's `%` by `-1` yields `0`
  for `PHP_INT_MIN`, but division by zero still throws `DivisionByZeroError`.
- With `strict_types=1`, passing a string to an `int` parameter, returning a
  `float` from an `int`-typed method, or otherwise mismatching declared types
  throws `TypeError`. Strict typing checks calls and returns; it does **not**
  make arithmetic checked. A calculation can silently become a float before a
  later `TypeError` or type mismatch.
- Without a return type, an overflowing subtraction returns a `float` value
  that still looks like a number to callers. Without strict types, scalar
  coercion can hide the mismatch even earlier.

## Observed behavior comparison

`fixtures/php-semantics/observe.php` runs the real PHP 8.4 runtime against
`fixtures/php-semantics/src/ArithmeticMethods.php`; tests assert the exact
observations.

| Example | Mathematical result | Observed PHP 8.4 behavior |
| --- | --- | --- |
| `sub(7, 3): int` | `4` | `int(4)` |
| `sub(PHP_INT_MIN, 1): int` | `-9223372036854775809` | `TypeError`: computed `float`, return type demands `int` |
| `subWithoutReturnType(PHP_INT_MIN, 1)` | `-9223372036854775809` | `float` `-9.2233720368547758E+18` |
| `subWithoutReturnType(PHP_INT_MAX, -1)` | `9223372036854775808` | `float` `9.2233720368547758E+18` |
| `sub("7", "3"): int` | not an integer call | `TypeError` under `strict_types=1` |
| `average(4, 6): int` via `intdiv($a + $b, 2)` | `5` | `int(5)` |
| `average(PHP_INT_MAX, PHP_INT_MAX): int` | `9223372036854775807` | addition promotes to `float`; `intdiv()` throws `TypeError` (argument must be `int`, `float` given) |
| `averageWithoutReturnType(PHP_INT_MAX, PHP_INT_MAX)` | `9223372036854775807` | `float` `9.2233720368547758E+18` (rounded, not exact) |
| `divide(7, 2)` / `divide(1, 0)` / `divide(PHP_INT_MIN, -1)` | `3` / undefined / `9223372036854775808` | `int(3)` / `DivisionByZeroError` / `ArithmeticError` |

The average example is the critical mismatch: even though the mathematical
average fits in `int`, the naive `$a + $b` overflows first, producing a float
or a `TypeError`. Proving the unbounded-integer average says nothing about
this PHP code unless the intermediate range and exception behavior are modeled
separately.

## Restricted source subset considered

`Pest\Formal\Source\SourceTranslationAssessment` records the candidate subset
evaluated for a future translator. It is **not** accepted in 1.0; currently
supported source syntax is empty.

Candidate constructs if translation were revisited:

- `declare(strict_types=1)` with a final class and one straight-line method;
- named parameters typed `int` or `bool`, and an `int` or `bool` return type;
- integer literals and `true`/`false`;
- a single `return` expression using `+`, `-`, `<`, `<=`, `>`, `>=`, `===`,
  `!==` and `&&` following PHP precedence and parentheses;
- nothing else.

Rejected constructs, each with a source location and fail-closed diagnostic:

- loose comparisons (`==`, `!=`) and every cast;
- function, method, constructor and dynamic calls;
- assignments, references and mutations;
- strings, floats, arrays, objects, property access and nullables;
- control flow (`if`, `match`, loops, `try`/`catch`), `throw` and `goto`;
- arithmetic that can leave the declared 64-bit range or promote to float;
- implicit coercion outside `declare(strict_types=1)`.

## Trusted components

- The declared PHP 8.4 64-bit target, validated at runtime by
  `PhpTargetPlatform::matchesRuntime()`.
- `nikic/php-parser` for AST parsing without executing user source.
- The typed unbounded-integer expression model and independent semantics
  evaluator, which never executes PHP closures.
- Pinned Lean 4.37.1, the existing theorem verifier and axiom policy.
- The reviewer-maintained syntax allowlist and rejection list in
  `SourceTranslationAssessment`.

## Fail-closed behavior

- Unsupported syntax is rejected with `file:line:column`; it is never
  approximated or ignored.
- While the decision is `no_go`, no PHP method body is translated. A request
  for source translation receives an `unsupported` outcome, not `proven`.
- Overflow promotion, strict-type failures and exceptional paths are never
  silently modeled as unbounded arithmetic.
- A failed proof attempt, timeout, missing toolchain or exhausted search is
  never reported as a refutation or a proof.
- Any future translation path requires a new reviewed ADR, a declared target
  platform and differential tests against real PHP behavior, including
  `PHP_INT_MIN`, `PHP_INT_MAX`, overflow promotion and exception paths.

## Decision

**No-go for automatic PHP source translation in 1.0.** Keep the typed property
DSL and explicit model adapters as the supported proof boundary. Document the
PHP runtime boundary and continue with bounded counterexample search (#14),
witness replay (#13/#15) and explicit model contracts (#16) instead of
claiming proofs about untranslated PHP source.
