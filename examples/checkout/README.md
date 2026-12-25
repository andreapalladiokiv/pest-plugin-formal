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
  models that equal floor-half splitter relation (`first = second`,
  `2*first <= total <= 2*first + 1`) and concludes `total <= first + second`,
  so deterministic bounded search refutes it with the minimal genuine
  counterexample `total=1, first=0, second=0`. The PHP predicates recompute
  the splitter output for `total`, compare it with the witness `first`/`second`
  assignments, and only report a violation when the witness actually matches
  the implementation output. `CounterexampleReplay` and the
  `counterexample()` helper independently recheck the witness, run the PHP
  predicate against `BuggyRoundingSplitter`, minimize within the budget, and
  print a reproducible `Replay:` command. A second witness
  (`total=3, first=1, second=1`) is also refuted for the buggy splitter and
  classified as `php_divergence` for the correct `PaymentSplitter`, while the
  earlier ambiguous assignment (`total=2, first=1, second=0`) is a model
  failure rather than a false PHP divergence.
- **Actual PHP outcomes:** samples `0..12` through `PaymentSplitter` satisfy
  `first + second == total`, non-negativity and the one-cent difference bound;
  odd totals through `BuggyRoundingSplitter` always lose one cent; a full
  `CheckoutCalculator::quote()` with a 15% coupon and 8.25% tax is checked
  against its declared integer-cent result.
- **Contracts and proofs:** attributes and the Pest `contract()` helper define
  integer checkout contracts, and typed property proofs check discount
  reconstruction and bounded split shares in real Lean.
