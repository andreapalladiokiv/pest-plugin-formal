<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class RefundStep
{
    public function __construct(
        public RefundRequest $request,
        public Outcome $outcome,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'step'): self
    {
        if (! isset($data['request'], $data['outcome']) || ! is_array($data['request']) || ! is_string($data['outcome'])) {
            throw new InvalidArgumentException("Invalid refund step in {$field}.");
        }

        return new self(
            RefundRequest::fromArray($data['request'], "{$field}.request"),
            Outcome::fromString($data['outcome']),
        );
    }

    /**
     * @return array{request: array{id: string, amount: string}, outcome: string}
     */
    public function toArray(): array
    {
        return [
            'request' => $this->request->toArray(),
            'outcome' => $this->outcome->value,
        ];
    }
}
