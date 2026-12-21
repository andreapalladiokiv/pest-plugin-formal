<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class ScenarioStep
{
    public function __construct(
        public int $index,
        public RefundRequest $request,
        public Outcome $outcome,
        public StepKind $expectedKind,
        public RefundState $expectedState,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'step'): self
    {
        foreach (['index', 'request', 'outcome', 'expectedKind', 'expectedState'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Missing {$field}.{$key}.");
            }
        }

        if (! is_int($data['index'])) {
            throw new InvalidArgumentException("Field {$field}.index must be a JSON integer.");
        }

        if (! is_array($data['request']) || ! is_array($data['expectedState'])) {
            throw new InvalidArgumentException("Fields {$field}.request and {$field}.expectedState must be objects.");
        }

        if (! is_string($data['outcome']) || ! is_string($data['expectedKind'])) {
            throw new InvalidArgumentException("Fields {$field}.outcome and {$field}.expectedKind must be strings.");
        }

        return new self(
            $data['index'],
            RefundRequest::fromArray($data['request'], "{$field}.request"),
            Outcome::fromString($data['outcome']),
            StepKind::fromString($data['expectedKind']),
            RefundState::fromArray($data['expectedState'], "{$field}.expectedState"),
        );
    }

    /**
     * @return array{index: int, request: array{id: string, amount: string}, outcome: string, expectedKind: string, expectedState: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'index' => $this->index,
            'request' => $this->request->toArray(),
            'outcome' => $this->outcome->value,
            'expectedKind' => $this->expectedKind->value,
            'expectedState' => $this->expectedState->toArray(),
        ];
    }
}
