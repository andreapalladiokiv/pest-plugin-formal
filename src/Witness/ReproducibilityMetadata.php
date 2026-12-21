<?php

declare(strict_types=1);

namespace Pest\Formal\Witness;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class ReproducibilityMetadata
{
    /** @var array<string, string|int|bool> */
    public readonly array $options;

    /**
     * @param  array<array-key, mixed>  $options
     */
    public function __construct(
        public string $generator,
        public string $targetPlatform,
        public ?string $solverVersion = null,
        public ?int $seed = null,
        array $options = [],
    ) {
        if (trim($generator) === '') {
            throw new InvalidArgumentException('Reproducibility generator must not be empty.');
        }

        if (trim($targetPlatform) === '') {
            throw new InvalidArgumentException('Reproducibility targetPlatform must not be empty.');
        }

        if ($solverVersion !== null && trim($solverVersion) === '') {
            throw new InvalidArgumentException('Reproducibility solverVersion must not be empty when supplied.');
        }

        $resolvedOptions = [];

        foreach ($options as $key => $value) {
            if (! is_string($key) || $key === '') {
                throw new InvalidArgumentException('Reproducibility option keys must be non-empty strings.');
            }

            if (! is_string($value) && ! is_int($value) && ! is_bool($value)) {
                throw new InvalidArgumentException("Reproducibility option {$key} must be a scalar string, int or bool.");
            }

            $resolvedOptions[$key] = $value;
        }

        $this->options = $resolvedOptions;
    }

    /**
     * @return array{generator: string, targetPlatform: string, solverVersion: ?string, seed: ?int, options: array<string, string|int|bool>}
     */
    public function toArray(): array
    {
        return [
            'generator' => $this->generator,
            'targetPlatform' => $this->targetPlatform,
            'solverVersion' => $this->solverVersion,
            'seed' => $this->seed,
            'options' => $this->options,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'reproducibility'): self
    {
        foreach (['generator', 'targetPlatform'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidWitnessException("Missing {$field}.{$key}.");
            }

            if (! is_string($data[$key]) || trim($data[$key]) === '') {
                throw new InvalidWitnessException("Field {$field}.{$key} must be a non-empty string.");
            }
        }

        $solverVersion = null;

        if (array_key_exists('solverVersion', $data) && $data['solverVersion'] !== null) {
            if (! is_string($data['solverVersion']) || trim($data['solverVersion']) === '') {
                throw new InvalidWitnessException("Field {$field}.solverVersion must be a string or null.");
            }

            $solverVersion = $data['solverVersion'];
        }

        $seed = null;

        if (array_key_exists('seed', $data) && $data['seed'] !== null) {
            if (! is_int($data['seed'])) {
                throw new InvalidWitnessException("Field {$field}.seed must be a JSON integer or null.");
            }

            $seed = $data['seed'];
        }

        $options = [];

        if (array_key_exists('options', $data)) {
            if (! is_array($data['options'])) {
                throw new InvalidWitnessException("Field {$field}.options must be a JSON object.");
            }

            foreach ($data['options'] as $key => $value) {
                if (! is_string($key) || $key === '') {
                    throw new InvalidWitnessException("Field {$field}.options keys must be non-empty strings.");
                }

                if (! is_string($value) && ! is_int($value) && ! is_bool($value)) {
                    throw new InvalidWitnessException("Field {$field}.options.{$key} must be a scalar value.");
                }

                $options[$key] = $value;
            }
        }

        try {
            return new self($data['generator'], $data['targetPlatform'], $solverVersion, $seed, $options);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidWitnessException($exception->getMessage(), 0, $exception);
        }
    }
}
