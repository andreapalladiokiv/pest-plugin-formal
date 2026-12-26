# Typed expression model and integer semantics

The property DSL is a small typed expression language. Expressions are parsed
symbolically with `nikic/php-parser`; PHP closures are never executed. The model
supports:

- integer variables (`integer()`) and Boolean variables (`boolean()`),
- integer literals and Boolean literals,
- integer addition (`+`), subtraction (`-`) and multiplication by an integer
  literal constant (`*`; at least one operand must be an integer literal, e.g.
  `$this->fee($x) * 100 <= $x * 5`),
- integer comparisons (`<`, `<=`, `>`, `>=`, `===`, `!==`),
- conjunction (`&&`).

Loose PHP comparisons (`==`, `!=`) are rejected because they perform implicit
coercions. Multiplication of two non-literal expressions (for example `$a * $b`),
division, modulo, casts, function calls, assignments and mutations are rejected
by the parser. Constant literal multiplication is accepted consistently by the
parser, `DeclaredSemantics`, domain contract validation and `checkContract()`;
Lean model obligations translate it as linear arithmetic for `omega` and
`modelProof()` still fails closed for mapped value-object conditions.

## Unbounded mathematical integers

Integer expressions denote **unbounded mathematical integers** (Lean's `Int`),
not machine words. There is no overflow, wrapping or promotion to floating
point. Subtraction is total: `0 - 1` is the integer `-1`. A property is checked
for every integer assignment satisfying its assumptions.

## Operator precedence

From tightest to loosest:

1. Parentheses and unary minus on an integer literal/expression.
2. Multiplication (`*`) by an integer literal constant.
3. Addition and subtraction (`+`, `-`), left-associative.
4. Comparisons (`<`, `<=`, `>`, `>=`, `===`, `!==`), non-associative in intent.
5. Conjunction (`&&`), left-associative.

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

## Finite enums and exhaustive match

The standalone [`examples/orders/`](../examples/orders/) project embeds these
exhaustive enum matches in an order/inventory finite state machine with proofs
and scenario conformance.

A PHP enum can be declared as a finite variable domain with
`finiteEnum(EnumClass::class)`:

```php
use function Pest\Formal\finiteEnum;

prove('a valid transition never leaves a terminal refund')
    ->forAll(
        state: finiteEnum(PaymentState::class),
        next: finiteEnum(PaymentState::class),
    )
    ->assuming(fn ($state, $next) => match ($state) {
        PaymentState::Pending => $next === PaymentState::Authorized,
        PaymentState::Authorized => $next === PaymentState::Captured,
        PaymentState::Captured => $next === PaymentState::Refunded,
        PaymentState::Refunded => false,
    })
    ->that(fn ($state, $next) => $state !== PaymentState::Refunded);
```

Every enum case becomes a distinct Lean constructor in a fixed-prefix
generated type, for example `PestFormalEnum_PaymentState.case_pending` and
`PestFormalEnum_PaymentState.case_refunded`, derived with decidable equality.
The `PestFormalEnum_`/`case_` prefixes prevent collisions with Lean keywords,
core declarations (`Option`, `Type`, and so on) or auto-generated recursor
declarations such as `Kind.rec`. Strict case identity is preserved: `===` and
`!==` compare enum cases only within the same PHP enum class, and comparing
cases from two different enums is rejected rather than approximated through
backing scalar values. An empty finite enum domain (an enum with no declared
cases) is rejected as an invalid specification instead of vacuously proving a
universal property over an uninhabited domain.

`match ($state) { ... }` is supported only for finite enum subjects and must
enumerate every declared case explicitly at the match's own nesting level. The
parser reports missing cases (including the source location of each missing
case declaration, which catches a newly added enum case in a stale match),
duplicate branches, branches from another enum, non-enum branch conditions,
and `default` branches with the offending `file:line:column`. Branch results
must have one consistent type; a finite enum-returning match preserves its
enum class identity. Each exhaustive match is compiled into a Lean `match`
over the generated inductive so real Lean proof checking covers every branch.

Model replay uses the same strict identity through `DeclaredSemantics`, and
the finite payment state machine example is also stated in
`lean/Formal/Payment.lean`.
