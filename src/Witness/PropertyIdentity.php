<?php

declare(strict_types=1);

namespace Pest\Formal\Witness;

use InvalidArgumentException;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\VariableReference;

/**
 * Stable identity of a property: its name plus a SHA-256 fingerprint of the
 * typed bindings, assumption and conclusion. Changing any expression makes an
 * old witness stale.
 */
final readonly class PropertyIdentity
{
    public const string ALGORITHM = 'sha256-v1';

    /**
     * @param  list<array{name: string, type: ExpressionType}>  $bindings
     */
    public function __construct(
        public string $name,
        public string $fingerprint,
        public array $bindings = [],
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Property identity name must not be empty.');
        }

        if (preg_match('/^[0-9a-f]{64}$/', $fingerprint) !== 1) {
            throw new InvalidArgumentException('Property identity fingerprint must be 64 lowercase hex characters.');
        }

        $seen = [];

        foreach ($bindings as $index => $binding) {
            if (! isset($binding['name'], $binding['type']) || ! is_string($binding['name']) || ! $binding['type'] instanceof ExpressionType) {
                throw new InvalidArgumentException("Invalid binding at property identity index {$index}.");
            }

            if (isset($seen[$binding['name']])) {
                throw new InvalidArgumentException("Duplicate property binding in identity: {$binding['name']}");
            }

            $seen[$binding['name']] = true;
        }
    }

    public static function fromSpecification(PropertySpecification $property): self
    {
        $bindings = [];
        $canonicalBindings = [];

        foreach ($property->bindings as $binding) {
            $bindings[] = ['name' => $binding->name, 'type' => $binding->type];
            $canonicalBindings[] = $binding->name.':'.$binding->type->value;
        }

        $canonical = implode("\n", [
            'pest-formal-property/v1',
            'name='.$property->name,
            'bindings='.implode(',', $canonicalBindings),
            'assumption='.self::canonicalExpression($property->assumption),
            'conclusion='.self::canonicalExpression($property->conclusion),
        ]);

        return new self($property->name, hash('sha256', $canonical), $bindings);
    }

    public function matchesSpecification(PropertySpecification $property): bool
    {
        return self::fromSpecification($property)->equals($this);
    }

    public function equals(self $other): bool
    {
        return $this->name === $other->name && $this->fingerprint === $other->fingerprint;
    }

    /**
     * @return array{name: string, fingerprint: string, algorithm: string, bindings: list<array{name: string, type: string}>}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'fingerprint' => $this->fingerprint,
            'algorithm' => self::ALGORITHM,
            'bindings' => array_map(
                static fn (array $binding): array => ['name' => $binding['name'], 'type' => $binding['type']->value],
                $this->bindings,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $field = 'property'): self
    {
        foreach (['name', 'fingerprint', 'algorithm', 'bindings'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidWitnessException("Missing {$field}.{$key}.");
            }
        }

        if (! is_string($data['name'])) {
            throw new InvalidWitnessException("Field {$field}.name must be a string.");
        }

        if (! is_string($data['fingerprint'])) {
            throw new InvalidWitnessException("Field {$field}.fingerprint must be a string.");
        }

        if ($data['algorithm'] !== self::ALGORITHM) {
            throw new StaleWitnessException("Unsupported property identity algorithm in {$field}.algorithm: ".get_debug_type($data['algorithm']));
        }

        if (! is_array($data['bindings']) || ! array_is_list($data['bindings'])) {
            throw new InvalidWitnessException("Field {$field}.bindings must be a JSON array.");
        }

        $bindings = [];

        foreach ($data['bindings'] as $index => $bindingData) {
            if (! is_array($bindingData) || ! isset($bindingData['name'], $bindingData['type']) || ! is_string($bindingData['name']) || ! is_string($bindingData['type'])) {
                throw new InvalidWitnessException("Invalid binding in {$field}.bindings[{$index}].");
            }

            $type = ExpressionType::tryFrom($bindingData['type']) ?? throw new InvalidWitnessException("Unknown binding type in {$field}.bindings[{$index}].type: {$bindingData['type']}");
            $bindings[] = ['name' => $bindingData['name'], 'type' => $type];
        }

        return new self($data['name'], $data['fingerprint'], $bindings);
    }

    private static function canonicalExpression(Expression $expression): string
    {
        if ($expression instanceof IntegerLiteral) {
            return 'int:'.$expression->value;
        }

        if ($expression instanceof BooleanLiteral) {
            return 'bool:'.($expression->value ? 'true' : 'false');
        }

        if ($expression instanceof VariableReference) {
            return 'var:'.$expression->name.':'.$expression->type->value;
        }

        if ($expression instanceof BinaryExpression) {
            return '('.$expression->operator->value.' '.self::canonicalExpression($expression->left).' '.self::canonicalExpression($expression->right).')';
        }

        throw new InvalidArgumentException('Unsupported expression class for property identity: '.$expression::class);
    }
}
