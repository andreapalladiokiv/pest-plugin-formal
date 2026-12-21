# Typed expression model and integer semantics

The property DSL is a small typed expression language. Expressions are parsed
symbolically with `nikic/php-parser`; PHP closures are never executed. The model
supports:

- integer variables (`integer()`) and Boolean variables (`boolean()`),
- integer literals and Boolean literals,
- integer addition (`+`) and subtraction (`-`),
- integer comparisons (`<`, `<=`, `>`, `>=`, `===`, `!==`),
- conjunction (`&&`).

Loose PHP comparisons (`==`, `!=`) are rejected because they perform implicit
coercions. Casts, function calls, assignments and mutations are also rejected
by the parser.

## Unbounded mathematical integers

Integer expressions denote **unbounded mathematical integers** (Lean's `Int`),
not machine words. There is no overflow, wrapping or promotion to floating
point. Subtraction is total: `0 - 1` is the integer `-1`. A property is checked
for every integer assignment satisfying its assumptions.

## Operator precedence

From tightest to loosest:

1. Parentheses and unary minus on an integer literal/expression.
2. Addition and subtraction (`+`, `-`), left-associative.
3. Comparisons (`<`, `<=`, `>`, `>=`, `===`, `!==`), non-associative in intent.
4. Conjunction (`&&`), left-associative.

Parentheses are recommended whenever comparisons and conjunctions are mixed.
The parser follows PHP's own precedence for the supported subset, so the AST
reflects PHP's grouping; unsupported operators are rejected rather than
re-grouped.

## Boundary with PHP runtime arithmetic

PHP integers are signed 64-bit values (on the supported 64-bit PHP 8.4
platform). PHP promotes an overflowing integer operation to a float, and
`PHP_INT_MIN - 1` or `PHP_INT_MAX + 12` therefore do not denote mathematical
integers. The formal expression model never executes PHP arithmetic and never
uses PHP integer values to prove a property.

Conformance tests that run PHP implementations against exported model scenarios
must keep scenario amounts and intermediate totals inside the documented
scenario bounds (see `docs/refund-model.md`). Those bounds are chosen so the
example PHP implementation stays within native PHP `int` range and can be
compared losslessly with the Lean model. Outside those bounds, a PHP result is
not evidence about the unbounded specification: a PHP implementation would need
explicit overflow checks or arbitrary-precision arithmetic and a separate
contract.

See [php-semantics.md](php-semantics.md) and
[ADR 0001](adr/0001-php-source-translation.md) for the observed PHP 8.4
bounds, overflow promotion, strict typing, exception paths and the no-go
decision for automatic source translation.
