<?php

declare(strict_types=1);

namespace Example\Ledger;

use InvalidArgumentException;
use JsonException;

final readonly class LedgerHistory
{
    public const string FORMAT = 'pest-formal-ledger-history';

    public const int VERSION = 1;

    /**
     * @param  list<LedgerStep>  $steps
     */
    public function __construct(
        public array $steps,
        public ?string $name = null,
    ) {}

    /**
     * @return array{format: string, version: int, name?: string, steps: list<array<string, string>>}
     */
    public function toArray(): array
    {
        $data = [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'steps' => array_map(static fn(LedgerStep $step): array => $step->toArray(), $this->steps),
        ];

        if ($this->name !== null) {
            $data['name'] = $this->name;
        }

        return $data;
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    public static function fromFile(string $path): self
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("Ledger history file not found: {$path}");
        }

        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid ledger history JSON: ' . $exception->getMessage(), 0, $exception);
        }

        if (! is_array($decoded) || ($decoded['format'] ?? null) !== self::FORMAT || ($decoded['version'] ?? null) !== self::VERSION) {
            throw new InvalidArgumentException('Unsupported ledger history format or version.');
        }

        if (! isset($decoded['steps']) || ! is_array($decoded['steps'])) {
            throw new InvalidArgumentException('Ledger history requires a steps list.');
        }

        $steps = [];

        foreach ($decoded['steps'] as $index => $step) {
            if (! is_array($step)) {
                throw new InvalidArgumentException("Invalid ledger step at index {$index}.");
            }

            $steps[] = LedgerStep::fromArray($step, "steps[{$index}]");
        }

        return new self($steps, isset($decoded['name']) && is_string($decoded['name']) ? $decoded['name'] : null);
    }
}
