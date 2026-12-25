<?php

declare(strict_types=1);

namespace Example\Ledger;

use InvalidArgumentException;

final readonly class LedgerStep
{
    public function __construct(
        public int $id,
        public Account $source,
        public Account $destination,
        public Money $amount,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'step'): self
    {
        foreach (['id', 'source', 'destination', 'minorUnits', 'currency'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Missing {$field}.{$key}.");
            }
        }

        return new self(
            self::decodeInt($data['id'], "{$field}.id"),
            Account::from((string) $data['source']),
            Account::from((string) $data['destination']),
            new Money(self::decodeInt($data['minorUnits'], "{$field}.minorUnits"), Currency::from((string) $data['currency'])),
        );
    }

    /**
     * @return array{id: string, source: string, destination: string, minorUnits: string, currency: string}
     */
    public function toArray(): array
    {
        return [
            'id' => (string) $this->id,
            'source' => $this->source->value,
            'destination' => $this->destination->value,
            'minorUnits' => (string) $this->amount->minorUnits,
            'currency' => $this->amount->currency->value,
        ];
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
}
