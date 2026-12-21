<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class RefundState
{
    /** @var list<RefundRequest> */
    public readonly array $processed;

    /** @var list<RefundRequest> */
    public readonly array $declined;

    /**
     * @param  array<array-key, RefundRequest>  $processed
     * @param  array<array-key, RefundRequest>  $declined
     */
    public function __construct(
        public readonly int $captured,
        public readonly int $refunded,
        array $processed = [],
        array $declined = [],
    ) {
        $this->processed = array_values($processed);
        $this->declined = array_values($declined);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'state'): self
    {
        foreach (['captured', 'refunded', 'processed', 'declined'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Missing {$key} in {$field}.");
            }
        }

        if (! is_array($data['processed']) || ! is_array($data['declined'])) {
            throw new InvalidArgumentException("Fields {$field}.processed and {$field}.declined must be arrays.");
        }

        $processed = [];
        $declined = [];

        foreach ($data['processed'] as $index => $request) {
            if (! is_array($request)) {
                throw new InvalidArgumentException("Invalid request in {$field}.processed[{$index}].");
            }

            $processed[] = RefundRequest::fromArray($request, "{$field}.processed[{$index}]");
        }

        foreach ($data['declined'] as $index => $request) {
            if (! is_array($request)) {
                throw new InvalidArgumentException("Invalid request in {$field}.declined[{$index}].");
            }

            $declined[] = RefundRequest::fromArray($request, "{$field}.declined[{$index}]");
        }

        return new self(
            IntegerCodec::decode($data['captured'], "{$field}.captured"),
            IntegerCodec::decode($data['refunded'], "{$field}.refunded"),
            $processed,
            $declined,
        );
    }

    /**
     * @return array{captured: string, refunded: string, processed: list<array{id: string, amount: string}>, declined: list<array{id: string, amount: string}>}
     */
    public function toArray(): array
    {
        return [
            'captured' => IntegerCodec::encode($this->captured),
            'refunded' => IntegerCodec::encode($this->refunded),
            'processed' => array_map(static fn (RefundRequest $request): array => $request->toArray(), $this->processed),
            'declined' => array_map(static fn (RefundRequest $request): array => $request->toArray(), $this->declined),
        ];
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }
}
