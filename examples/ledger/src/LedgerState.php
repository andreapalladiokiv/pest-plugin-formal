<?php

declare(strict_types=1);

namespace Example\Ledger;

use InvalidArgumentException;

/**
 * Complete immutable ledger state. `balances` is keyed by "CURRENCY:account"
 * and stores signed minor units; every accepted transaction keeps the sum of
 * balances for each currency at zero.
 */
final readonly class LedgerState
{
    /**
     * @param  list<Transaction>  $transactions
     * @param  array<string, int>  $balances
     */
    public function __construct(
        public array $transactions = [],
        public array $balances = [],
    ) {}

    public static function initial(): self
    {
        return new self([], []);
    }

    public function hasTransaction(int $id): bool
    {
        foreach ($this->transactions as $transaction) {
            if ($transaction->id === $id) {
                return true;
            }
        }

        return false;
    }

    public function balance(Account $account, Currency $currency): int
    {
        return $this->balances[self::balanceKey($account, $currency)] ?? 0;
    }

    public function currencyTotal(Currency $currency): int
    {
        $total = 0;

        foreach (Account::cases() as $account) {
            $total += $this->balance($account, $currency);
        }

        return $total;
    }

    public function withTransaction(Transaction $transaction): self
    {
        $amount = $transaction->debit->amount;
        $currency = $amount->currency;
        $balances = $this->balances;
        $sourceKey = self::balanceKey($transaction->credit->account, $currency);
        $destinationKey = self::balanceKey($transaction->debit->account, $currency);
        $balances[$sourceKey] = ($balances[$sourceKey] ?? 0) - $amount->minorUnits;
        $balances[$destinationKey] = ($balances[$destinationKey] ?? 0) + $amount->minorUnits;

        return new self([...$this->transactions, $transaction], $balances);
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /**
     * @return array{transactions: list<array{id: int, debit: array{account: string, minorUnits: int, currency: string}, credit: array{account: string, minorUnits: int, currency: string}}>, balances: array<string, int>}
     */
    public function toArray(): array
    {
        $balances = $this->balances;
        ksort($balances);

        return [
            'transactions' => array_map(static fn(Transaction $transaction): array => [
                'id' => $transaction->id,
                'debit' => [
                    'account' => $transaction->debit->account->value,
                    'minorUnits' => $transaction->debit->amount->minorUnits,
                    'currency' => $transaction->debit->amount->currency->value,
                ],
                'credit' => [
                    'account' => $transaction->credit->account->value,
                    'minorUnits' => $transaction->credit->amount->minorUnits,
                    'currency' => $transaction->credit->amount->currency->value,
                ],
            ], $this->transactions),
            'balances' => $balances,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'state'): self
    {
        if (! isset($data['transactions'], $data['balances']) || ! is_array($data['transactions']) || ! is_array($data['balances'])) {
            throw new InvalidArgumentException("Invalid ledger state in {$field}.");
        }

        $transactions = [];

        foreach ($data['transactions'] as $index => $transactionData) {
            if (! is_array($transactionData) || ! is_array($transactionData['debit'] ?? null) || ! is_array($transactionData['credit'] ?? null)) {
                throw new InvalidArgumentException("Invalid transaction at {$field}.transactions[{$index}].");
            }

            $id = self::decodeInt($transactionData['id'] ?? null, "{$field}.transactions[{$index}].id");
            $debit = self::entryFromArray($transactionData['debit'], "{$field}.transactions[{$index}].debit");
            $credit = self::entryFromArray($transactionData['credit'], "{$field}.transactions[{$index}].credit");
            $transactions[] = new Transaction($id, $debit, $credit);
        }

        $balances = [];

        foreach ($data['balances'] as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException("Balance keys in {$field}.balances must be strings.");
            }

            $balances[$key] = self::decodeInt($value, "{$field}.balances.{$key}");
        }

        return new self($transactions, $balances);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function entryFromArray(array $data, string $field): Entry
    {
        $account = $data['account'] ?? null;
        $currency = $data['currency'] ?? null;

        if (! is_string($account) || ! is_string($currency)) {
            throw new InvalidArgumentException("Invalid entry account/currency in {$field}.");
        }

        return new Entry(
            Account::from($account),
            new Money(self::decodeInt($data['minorUnits'] ?? null, "{$field}.minorUnits"), Currency::from($currency)),
        );
    }

    private static function decodeInt(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^(?:0|-?[1-9][0-9]*)$/', $value) === 1) {
            $decoded = filter_var($value, FILTER_VALIDATE_INT);

            if (is_int($decoded)) {
                return $decoded;
            }
        }

        throw new InvalidArgumentException("Expected a signed 64-bit integer in {$field}.");
    }

    private static function balanceKey(Account $account, Currency $currency): string
    {
        return $currency->value . ':' . $account->value;
    }
}
