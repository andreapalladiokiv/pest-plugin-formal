<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

use InvalidArgumentException;

/**
 * An immutable event produced by a transition. Events are the only inputs to
 * event application, which is shared by proof obligations and scenarios.
  * @api
  */
final readonly class StatefulEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $type,
        public array $payload = [],
    ) {
        if (trim($type) === '') {
            throw new InvalidArgumentException('Stateful event type must not be empty.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'event'): self
    {
        if (! isset($data['type'], $data['payload']) || ! is_string($data['type']) || ! is_array($data['payload'])) {
            throw new InvalidArgumentException("Invalid stateful event in {$field}.");
        }

        return new self($data['type'], $data['payload']);
    }

    /**
     * @return array{type: string, payload: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'payload' => $this->payload,
        ];
    }
}
