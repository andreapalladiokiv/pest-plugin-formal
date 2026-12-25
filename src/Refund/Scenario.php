<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class Scenario
{
    /**
     * @param  list<ScenarioStep>  $steps
     */
    public function __construct(
        public string $name,
        public RefundState $initialState,
        public array $steps,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'scenario'): self
    {
        foreach (['name', 'initialState', 'steps'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Missing {$field}.{$key}.");
            }
        }

        if (! is_string($data['name']) || ! is_array($data['initialState']) || ! is_array($data['steps'])) {
            throw new InvalidArgumentException("Invalid shape in {$field}.");
        }

        $steps = [];

        foreach ($data['steps'] as $index => $step) {
            if (! is_array($step)) {
                throw new InvalidArgumentException("Invalid step in {$field}.steps[{$index}].");
            }

            $parsed = ScenarioStep::fromArray($step, "{$field}.steps[{$index}]");

            if ($parsed->index !== $index) {
                throw new InvalidArgumentException("Step index {$parsed->index} does not match position {$index} in {$field}.");
            }

            $steps[] = $parsed;
        }

        return new self(
            $data['name'],
            RefundState::fromArray($data['initialState'], "{$field}.initialState"),
            $steps,
        );
    }

    /**
     * @return array{name: string, initialState: array<string, mixed>, steps: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'initialState' => $this->initialState->toArray(),
            'steps' => array_map(static fn (ScenarioStep $step): array => $step->toArray(), $this->steps),
        ];
    }
}
