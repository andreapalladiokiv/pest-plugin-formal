<?php

declare(strict_types=1);

namespace Pest\Formal\SelfVerification;

use InvalidArgumentException;

/**
 * One well-typed assignment and the Lean model's expected evaluation.
  * @api
 */
final readonly class SelfVerificationAssignment
{
    /**
     * @param  array<string, string|bool>  $values  Integer values are decimal strings.
     */
    public function __construct(
        public string $name,
        public array $values,
        public bool $assumption,
        public bool $conclusion,
        public bool $obligation,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Self-verification assignment name must not be empty.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['name', 'values', 'assumption', 'conclusion', 'obligation'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Missing self-verification assignment field: {$key}.");
            }
        }

        if (! is_string($data['name']) || ! is_array($data['values'])
            || ! is_bool($data['assumption']) || ! is_bool($data['conclusion']) || ! is_bool($data['obligation'])) {
            throw new InvalidArgumentException('Malformed self-verification assignment.');
        }

        $values = [];

        foreach ($data['values'] as $name => $value) {
            if (! is_string($name) || (! is_string($value) && ! is_bool($value))) {
                throw new InvalidArgumentException('Self-verification assignment values must be decimal strings or booleans.');
            }

            $values[$name] = $value;
        }

        return new self(
            $data['name'],
            $values,
            $data['assumption'],
            $data['conclusion'],
            $data['obligation'],
        );
    }
}
