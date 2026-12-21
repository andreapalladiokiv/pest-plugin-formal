<?php

declare(strict_types=1);

namespace Pest\Formal\Witness;

use Pest\Formal\Semantics\DeclaredSemantics;

/**
 * @api
 */
final readonly class WitnessSemantics
{
    public function __construct(
        public string $name,
        public int $version,
    ) {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('Witness semantics name must not be empty.');
        }

        if ($version < 1) {
            throw new \InvalidArgumentException('Witness semantics version must be positive.');
        }
    }

    public static function current(): self
    {
        return new self(DeclaredSemantics::NAME, DeclaredSemantics::VERSION);
    }

    public function isCurrent(): bool
    {
        return $this->name === DeclaredSemantics::NAME && $this->version === DeclaredSemantics::VERSION;
    }

    public function equals(self $other): bool
    {
        return $this->name === $other->name && $this->version === $other->version;
    }

    /**
     * @return array{name: string, version: int}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'version' => $this->version];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'semantics'): self
    {
        if (! array_key_exists('name', $data) || ! array_key_exists('version', $data)) {
            throw new InvalidWitnessException("Missing {$field} name or version.");
        }

        if (! is_string($data['name'])) {
            throw new InvalidWitnessException("Field {$field}.name must be a string.");
        }

        if (! is_int($data['version'])) {
            throw new InvalidWitnessException("Field {$field}.version must be a JSON integer.");
        }

        try {
            return new self($data['name'], $data['version']);
        } catch (\InvalidArgumentException $exception) {
            throw new InvalidWitnessException($exception->getMessage(), 0, $exception);
        }
    }
}
