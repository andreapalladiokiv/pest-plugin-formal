# Double-entry ledger example

A standalone Pest 5 project modelling a small integer-cent payments ledger
with immutable `Money`/`Entry`/`Transaction` value objects, explicit field
mappings, method contracts, an optional PHPStan rule check, real Lean proofs,
bounded stateful exploration and replay/snapshot equivalence.

The PHP domain code in `src/` is native, hand-written code. The Lean model in
`lean/` and the Pest Formal specs are explicit specifications; automatic PHP
source translation remains no-go (ADR 0001).

## Requirements and commands

PHP 8.4, Composer 2 and Lean 4.37.1 via elan (the pinned `lean-toolchain` is
`v4.37.1`). From `examples/ledger/`:

```bash
composer install --no-interaction --prefer-dist
vendor/bin/pest
vendor/bin/pest --filter=Ledger.replaySplit_eq_full
vendor/bin/pest --parallel
composer analyse
composer analyse:invalid
vendor/bin/pest-formal verify --manifest=checks.json --json
php replay-ledger.php --history=histories/posting-lifecycle.json --variant=correct
php replay-ledger.php --history=histories/posting-lifecycle.json --variant=duplicate
```

`composer analyse` runs the optional PHPStan domain-contract rule against the
passing `TransferPolicy`; `composer analyse:invalid` is expected to exit `1`
with three source-located diagnostics for `fixtures/InvalidLedgerContract.php`
(stale enum case, misspelled Money field and incompatible operand types). The
CLI report run exits `0` with `pest-formal-report` v1, two `lean_proof` checks
and one `model_proof` property check; filtering to a nonexistent check exits
`3` with `status: empty`.

The `replay-ledger.php` `correct` variant exits `0` with `No divergence`. The
`duplicate` variant uses `DuplicateAcceptingLedger`, which posts a duplicate
transfer id instead of declining it; it exits `1` with
`Divergence reproduced` and the first diverging step/balance.

## What is exercised

- **Value objects and structural equality:** `Currency`, `Money`, `Account`,
  `Entry` and `Transaction` mapped explicitly through
  `LedgerMappingProvider`; nested value objects are checked by
  `ValueObjectSemantics` and verified by `ValueObjectLeanVerifier` in Lean.
- **Contracts:** `TransferPolicy::buildTransaction` declares `Requires` and
  `Ensures` attributes over mapped nested value objects, including positive
  transfer id, distinct debit/credit accounts, matching positive amounts and
  currency, and is validated both through `domainContract()` and the optional
  PHPStan rule; tests also check that inputs satisfying the preconditions
  build a `Transaction` while invalid id/same-account inputs throw.
  `TransferLimits::remainingAfter` is declared with the Pest `contract()`
  helper.
- **Proofs:** local Lean theorems in `lean/lean/Ledger.lean` prove posting
  preserves the zero-sum balance total, that decoding a validated encoded
  snapshot restores the state (`Ledger.restore_snapshot`), that malformed
  encoded snapshots are rejected (`Ledger.restore_rejects_malformed`), and
  that restoring an encoded snapshot plus suffix replay equals full replay
  (`Ledger.replaySplit_eq_full`). Typed property proofs cover posting
  conservation and bounded transfers.
- **Replay/snapshot equivalence:** `LedgerReplayer::atSplit()` checks every
  split `0..n`, restoring a serialized `LedgerSnapshot` and comparing suffix
  replay with the full path.
- **Stateful property and proofs:** `LedgerMachine` describes command/event
  rules and invariants (zero-sum balances per currency, unique transaction
  ids and journal/balance agreement). `StatefulExplorer` explores bounded
  traces and catches a duplicate-posting mutation. The explicit Lean model in
  `lean/Formal/LedgerStateful.lean` models the command validation, posted
  transactions, account balances and id list; `StatefulObligationVerifier`
  proves all three invariants' base and preservation obligations (6/6
  verified) rather than trivial `True` placeholders.
- **Failing mutation fixture:** `DuplicateAcceptingLedger`, the CLI mutation
  variant, the invalid contract fixture and the stateful duplicate mutation all
  demonstrate that the checks fail closed when the ledger breaks idempotency.
