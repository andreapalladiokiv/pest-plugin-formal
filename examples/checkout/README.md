# Checkout pricing example

A standalone Pest 5 project for integer-cent checkout calculations: coupons
and tax in basis points, installment rounding, intermediate range/divisor
safety, overflow risk, bounded counterexample search, witness replay and
minimization, plus Lean property proofs.

## Requirements and commands

PHP 8.4, Composer 2 and Lean 4.37.1 via elan (pinned `lean-toolchain` is
`v4.37.1`). From `examples/checkout/`:

```bash
composer install --no-interaction --prefer-dist
vendor/bin/pest
vendor/bin/pest --filter='Counterexample split rounding witness'
vendor/bin/pest --filter='Lean proof'
vendor/bin/pest --parallel
vendor/bin/pest-formal replay \
  --spec=properties/split.php \
  --witness=witness.json \
  --php=predicates/split.php \
  --budget=200
```

Generate the witness again from the deterministic bounded search (limits
`0..4`, budget `1000`):

```bash
vendor/bin/pest --filter='finds, replays and minimizes'
```

## What is exercised

- **Arithmetic safety obligations:** the expression
  `intdiv(($subtotalMinor * $percentBasisPoints), 10000)` is verified as two
  separate model-only Lean obligations. With the precondition
  `0 <= subtotalMinor <= 1000000000` and `0 <= percentBasisPoints <= 10000`,
  the multiplication range and divisor `10000` obligations are both proven.
  Without the upper bounds the range obligation fails while the divisor
  obligation still succeeds.
- **Overflow-risk example:** mathematically `PHP_INT_MAX * 10000 / 10000`
  equals `PHP_INT_MAX`, but PHP 8.4 promotes the intermediate multiplication to
  `float` and `CheckoutCalculator::discountMinor(PHP_INT_MAX, 10000)` throws
  `TypeError`. `PhpArithmeticModel` reports the same overflow.
- **Buggy rounding implementation:** `BuggyRoundingSplitter` gives both
  installments `intdiv($total, 2)`, losing the odd cent. The declared property
  `total <= first + second` is refuted by deterministic bounded search with the
  minimal witness `total=1, first=0, second=0`. `CounterexampleReplay` and the
  `counterexample()` helper independently recheck the witness, run the PHP
  predicate against `BuggyRoundingSplitter`, minimize within the budget, and
  print a reproducible `Replay:` command. The same witness against the correct
  `PaymentSplitter` is classified as `php_divergence`, demonstrating that model
  refutation and PHP agreement are reported separately.
- **Actual PHP outcomes:** samples `0..12` through `PaymentSplitter` satisfy
  `first + second == total`, non-negativity and the one-cent difference bound;
  odd totals through `BuggyRoundingSplitter` always lose one cent; a full
  `CheckoutCalculator::quote()` with a 15% coupon and 8.25% tax is checked
  against its declared integer-cent result.
- **Contracts and proofs:** attributes and the Pest `contract()` helper define
  integer checkout contracts, and typed property proofs check discount
  reconstruction and bounded split shares in real Lean.
