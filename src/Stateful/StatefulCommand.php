<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

use InvalidArgumentException;

/**
 * A concrete command value sent to a stateful specification. The command name
 * selects the transition rule and arguments carry its typed payload.
  * @api
  */
final readonly class StatefulCommand
{
    /**
     * @param  array<string, mixed>  $arguments
     */
    public function __construct(
        public string $name,
        public array $arguments = [],
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Stateful command name must not be empty.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'command'): self
    {
        if (! isset($data['name'], $data['arguments']) || ! is_string($data['name']) || ! is_array($data['arguments'])) {
            throw new InvalidArgumentException("Invalid stateful command in {$field}.");
        }

        return new self($data['name'], $data['arguments']);
    }

    /**
     * @return array{name: string, arguments: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'arguments' => $this->arguments,
        ];
    }

    public function equals(self $other): bool
    {
        return $this->name === $other->name && $this->arguments === $other->arguments;
    }
}
