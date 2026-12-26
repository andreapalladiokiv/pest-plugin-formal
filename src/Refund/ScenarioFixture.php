<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;
use JsonException;

/**
 * @api
 */
final readonly class ScenarioFixture
{
    public const string FORMAT = 'pest-formal-refund-scenarios';

    public const int VERSION = 1;

    /**
     * @param  list<Scenario>  $scenarios
     */
    public function __construct(
        public int $version,
        public int $seed,
        public ScenarioBounds $bounds,
        public array $scenarios,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['format', 'version', 'seed', 'bounds', 'scenarios'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Missing fixture field: {$key}.");
            }
        }

        if ($data['format'] !== self::FORMAT) {
            throw new InvalidArgumentException('Unsupported scenario fixture format.');
        }

        if (! is_int($data['version']) || $data['version'] !== self::VERSION) {
            throw new InvalidArgumentException('Unsupported scenario fixture version.');
        }

        if (! is_array($data['bounds']) || ! is_array($data['scenarios'])) {
            throw new InvalidArgumentException('Fixture bounds and scenarios must be JSON objects/arrays.');
        }

        $scenarios = [];

        foreach ($data['scenarios'] as $index => $scenario) {
            if (! is_array($scenario)) {
                throw new InvalidArgumentException("Invalid scenario at index {$index}.");
            }

            $scenarios[] = Scenario::fromArray($scenario, "scenarios[{$index}]");
        }

        return new self(
            $data['version'],
            IntegerCodec::decode($data['seed'], 'seed'),
            ScenarioBounds::fromArray($data['bounds']),
            $scenarios,
        );
    }

    public static function fromJson(string $json): self
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid scenario fixture JSON: ' . $exception->getMessage(), 0, $exception);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Scenario fixture JSON must contain an object.');
        }

        return self::fromArray($decoded);
    }

    /**
     * @return array{format: string, version: int, seed: string, bounds: array<string, mixed>, scenarios: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'format' => self::FORMAT,
            'version' => $this->version,
            'seed' => IntegerCodec::encode($this->seed),
            'bounds' => $this->bounds->toArray(),
            'scenarios' => array_map(static fn(Scenario $scenario): array => $scenario->toArray(), $this->scenarios),
        ];
    }

    public function scenario(string $name): Scenario
    {
        foreach ($this->scenarios as $scenario) {
            if ($scenario->name === $name) {
                return $scenario;
            }
        }

        throw new InvalidArgumentException("Scenario not found: {$name}");
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }
}
