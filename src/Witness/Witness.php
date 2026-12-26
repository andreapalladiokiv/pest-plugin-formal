<?php

declare(strict_types=1);

namespace Pest\Formal\Witness;

use InvalidArgumentException;
use JsonException;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\ExpressionType;

/**
 * Versioned, portable counterexample witness.
 *
 * A witness carries the property identity/fingerprint, semantics identity,
 * typed assignments and reproducibility metadata. It is accepted only after
 * shape validation and, when a property is supplied, freshness/completeness
 * checks against that property.
  * @api
  */
final readonly class Witness
{
    public const string FORMAT = 'pest-formal-witness';

    public const int VERSION = 1;

    /**
     * @param  array<string, TypedAssignment>  $assignments
     */
    public function __construct(
        public PropertyIdentity $property,
        public WitnessSemantics $semantics,
        public array $assignments,
        public ReproducibilityMetadata $reproducibility,
    ) {
        foreach ($assignments as $name => $assignment) {
            if ($name !== $assignment->name) {
                throw new InvalidWitnessException("Assignment key {$name} does not match assignment name {$assignment->name}.");
            }
        }

        if ($property->bindings !== []) {
            $bindingNames = [];

            foreach ($property->bindings as $binding) {
                $bindingNames[$binding['name']] = $binding['type'];

                if (! isset($assignments[$binding['name']])) {
                    throw new InvalidWitnessException("Witness is incomplete: missing assignment for variable {$binding['name']}.");
                }

                if ($assignments[$binding['name']]->type !== $binding['type']) {
                    throw new InvalidWitnessException("Witness assignment {$binding['name']} has the wrong type.");
                }

                $enumClass = $binding['enumClass'] ?? null;

                if ($binding['type'] === ExpressionType::Enum && is_string($enumClass)) {
                    $value = $assignments[$binding['name']]->value;

                    $actualClass = $value instanceof \UnitEnum ? $value::class : null;

                    if ($actualClass === null || $actualClass !== ltrim($enumClass, '\\')) {
                        throw new InvalidWitnessException(
                            "Witness assignment {$binding['name']} must be an enum case of {$enumClass}.",
                        );
                    }
                }
            }

            foreach (array_keys($assignments) as $name) {
                if (! isset($bindingNames[$name])) {
                    throw new InvalidWitnessException("Witness assignment references unknown variable: {$name}");
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $assignments
     */
    public static function forProperty(
        PropertySpecification $property,
        array $assignments,
        ReproducibilityMetadata $reproducibility,
        ?WitnessSemantics $semantics = null,
    ): self {
        $identities = self::validateAssignments($property, $assignments, true);
        $ordered = [];

        foreach ($property->bindings as $binding) {
            $ordered[$binding->name] = $identities[$binding->name];
        }

        return new self(
            PropertyIdentity::fromSpecification($property),
            $semantics ?? WitnessSemantics::current(),
            $ordered,
            $reproducibility,
        );
    }

    /**
     * @return array<string, int|bool|\UnitEnum>
     */
    public function values(): array
    {
        $values = [];

        foreach ($this->assignments as $name => $assignment) {
            $values[$name] = $assignment->value;
        }

        return $values;
    }

    public function assignment(string $name): TypedAssignment
    {
        return $this->assignments[$name] ?? throw new InvalidWitnessException("Witness has no assignment for {$name}.");
    }

    public function isFreshFor(PropertySpecification $property): bool
    {
        try {
            $this->assertMatches($property);

            return true;
        } catch (InvalidWitnessException) {
            return false;
        }
    }

    /**
     * Validates that the witness is fresh for the exact property and complete
     * for its typed bindings.
     */
    public function assertMatches(PropertySpecification $property): void
    {
        $identity = PropertyIdentity::fromSpecification($property);

        if (! $this->property->equals($identity)) {
            throw new StaleWitnessException(
                "Witness is stale for property \"{$property->name}\": property identity/fingerprint does not match the supplied specification.",
            );
        }

        if (! $this->semantics->isCurrent()) {
            throw new StaleWitnessException(
                "Witness semantics {$this->semantics->name}/v{$this->semantics->version} is stale; expected " . WitnessSemantics::current()->name . '/v' . WitnessSemantics::current()->version . '.',
            );
        }

        $raw = [];

        foreach ($this->assignments as $name => $assignment) {
            $raw[$name] = $assignment->value;
        }

        self::validateAssignments($property, $raw, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if (! $this->semantics->isCurrent()) {
            throw new StaleWitnessException('Cannot serialize a witness with stale semantics.');
        }

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'property' => $this->property->toArray(),
            'semantics' => $this->semantics->toArray(),
            'assignments' => array_values(array_map(
                static fn(TypedAssignment $assignment): array => $assignment->toArray(),
                $this->assignments,
            )),
            'reproducibility' => $this->reproducibility->toArray(),
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    public static function fromJson(string $json, ?PropertySpecification $expectedProperty = null): self
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidWitnessException('Invalid witness JSON: ' . $exception->getMessage(), 0, $exception);
        }

        if (! is_array($decoded)) {
            throw new InvalidWitnessException('Witness JSON must contain an object.');
        }

        return self::fromArray($decoded, $expectedProperty);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, ?PropertySpecification $expectedProperty = null): self
    {
        try {
            return self::parseArray($data, $expectedProperty);
        } catch (InvalidWitnessException $exception) {
            throw $exception;
        } catch (InvalidArgumentException $exception) {
            throw new InvalidWitnessException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function parseArray(array $data, ?PropertySpecification $expectedProperty): self
    {
        foreach (['format', 'version', 'property', 'semantics', 'assignments', 'reproducibility'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidWitnessException("Missing witness field: {$key}.");
            }
        }

        if ($data['format'] !== self::FORMAT) {
            throw new InvalidWitnessException('Unsupported witness format.');
        }

        if (! is_int($data['version']) || $data['version'] !== self::VERSION) {
            throw new InvalidWitnessException('Unsupported witness version.');
        }

        if (! is_array($data['property'])) {
            throw new InvalidWitnessException('Field property must be a JSON object.');
        }

        if (! is_array($data['semantics'])) {
            throw new InvalidWitnessException('Field semantics must be a JSON object.');
        }

        if (! is_array($data['assignments']) || ! array_is_list($data['assignments'])) {
            throw new InvalidWitnessException('Field assignments must be a JSON array.');
        }

        if (! is_array($data['reproducibility'])) {
            throw new InvalidWitnessException('Field reproducibility must be a JSON object.');
        }

        $property = PropertyIdentity::fromArray($data['property']);
        $semantics = WitnessSemantics::fromArray($data['semantics']);

        if (! $semantics->isCurrent()) {
            throw new StaleWitnessException(
                "Witness semantics {$semantics->name}/v{$semantics->version} is stale; expected " . WitnessSemantics::current()->name . '/v' . WitnessSemantics::current()->version . '.',
            );
        }

        $assignments = [];

        foreach ($data['assignments'] as $index => $assignmentData) {
            if (! is_array($assignmentData)) {
                throw new InvalidWitnessException("Witness assignment at index {$index} must be a JSON object.");
            }

            $assignment = TypedAssignment::fromArray($assignmentData, "assignments[{$index}]");

            if (isset($assignments[$assignment->name])) {
                throw new InvalidWitnessException("Duplicate witness assignment: {$assignment->name}");
            }

            $assignments[$assignment->name] = $assignment;
        }

        $reproducibility = ReproducibilityMetadata::fromArray($data['reproducibility']);
        $witness = new self($property, $semantics, $assignments, $reproducibility);

        if ($expectedProperty !== null) {
            $witness->assertMatches($expectedProperty);
        }

        return $witness;
    }

    /**
     * @param  array<string, mixed>  $assignments
     * @return array<string, TypedAssignment>
     */
    private static function validateAssignments(PropertySpecification $property, array $assignments, bool $requireExactBindingSet): array
    {
        $bindings = [];

        foreach ($property->bindings as $binding) {
            $bindings[$binding->name] = $binding;
        }

        $result = [];

        foreach ($bindings as $name => $binding) {
            if (! array_key_exists($name, $assignments)) {
                throw new InvalidWitnessException("Witness is incomplete: missing assignment for variable {$name}.");
            }

            $value = $assignments[$name];

            if ($binding->type === ExpressionType::Integer) {
                if (! is_int($value)) {
                    throw new InvalidWitnessException("Witness assignment {$name} must be an integer, got " . get_debug_type($value) . '.');
                }
            } elseif ($binding->type === ExpressionType::Boolean) {
                if (! is_bool($value)) {
                    throw new InvalidWitnessException("Witness assignment {$name} must be a bool, got " . get_debug_type($value) . '.');
                }
            } elseif ($binding->type === ExpressionType::Enum) {
                if (! $value instanceof \UnitEnum || ! enum_exists($value::class)) {
                    throw new InvalidWitnessException(
                        "Witness assignment {$name} must be an actual enum case of {$binding->enumClass}, got " . get_debug_type($value) . '.',
                    );
                }

                $actualClass = $value::class;
                $expectedClass = ltrim((string) $binding->enumClass, '\\');

                if ($actualClass !== $expectedClass) {
                    throw new InvalidWitnessException(
                        "Witness assignment {$name} must be an enum case of {$expectedClass}, got {$actualClass}.",
                    );
                }

                $matched = false;

                foreach ($expectedClass::cases() as $case) {
                    if ($case === $value) {
                        $matched = true;

                        break;
                    }
                }

                if (! $matched) {
                    throw new InvalidWitnessException(
                        "Witness assignment {$name} must be a declared case of {$expectedClass}.",
                    );
                }
            } else {
                throw new InvalidWitnessException("Unsupported witness assignment type for {$name}: {$binding->type->value}");
            }

            $result[$name] = new TypedAssignment($name, $binding->type, $value);
        }

        if ($requireExactBindingSet) {
            foreach (array_keys($assignments) as $name) {
                if (! isset($bindings[$name])) {
                    throw new InvalidWitnessException("Witness assignment references unknown variable: {$name}");
                }
            }
        }

        return $result;
    }
}
