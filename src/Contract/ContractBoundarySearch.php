<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Exception;
use InvalidArgumentException;
use Pest\Formal\Domain\MappedTypeKind;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Domain\ValueObjectValue;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Semantics\DeclaredSemantics;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * Fallback boundary search for constructors/factories without #[Invariant] or
 * constructor #[Requires] attributes. Given already sampled accepted and
 * refused inputs, halves the interval between an accepted baseline and a
 * confirmed refused value at both ends of each searchable integer field, then
 * adds the last accepted/first refused values and their neighbours as inputs.
 * Only edges of one continuous accepted range are found; constructors with
 * disconnected accepted sets (for example even numbers only) need an attribute.
 *
 * @internal
 */
final class ContractBoundarySearch
{
    public const int MAX_HALVING_STEPS_PER_BOUND = 64;

    public const int MAX_ANCHOR_ATTEMPTS_PER_SIDE = 4;

    private const int MAX_NEIGHBOUR_DISTANCE = 2;

    public function __construct(
        private readonly ?ValueObjectMappingRegistry $mappings = null,
        private readonly DeclaredSemantics $semantics = new DeclaredSemantics(),
    ) {}

    /**
     * @param  list<array<string, mixed>>  $samples
     * @param  array<string, mixed>  $details
     * @return array{additions: list<array<string, mixed>>, metadata: ?array<string, mixed>}
     */
    public function search(MethodContract $contract, array $samples, array $details): array
    {
        if ($contract->isConstructor) {
            return ['additions' => [], 'metadata' => null];
        }

        $discardedIndices = [];

        foreach ($details['discarded'] ?? [] as $discarded) {
            if (! is_array($discarded) || ($discarded['kind'] ?? null) !== 'construction') {
                continue;
            }

            $index = $discarded['index'] ?? null;

            if (is_int($index)) {
                $discardedIndices[$index] = true;
            }
        }

        /** @var array<int, array<string, mixed>> $normalizedByIndex */
        $normalizedByIndex = [];
        /** @var array<string, string> $outcomes */
        $outcomes = [];
        /** @var array<string, true> $existingKeys */
        $existingKeys = [];
        $baseline = null;

        foreach ($samples as $index => $sample) {
            try {
                $normalized = ContractSampleNormalizer::normalize($contract, $sample, $this->mappings);
            } catch (InvalidArgumentException) {
                continue;
            }

            $normalizedByIndex[$index] = $normalized;
            $key = $this->sampleKey($normalized);
            $existingKeys[$key] = true;

            if (! isset($outcomes[$key])) {
                if (isset($discardedIndices[$index])) {
                    $outcomes[$key] = 'refused';
                } elseif ($this->requiresHold($contract, $normalized)) {
                    $outcomes[$key] = 'accepted';

                    if ($baseline === null) {
                        $baseline = $normalized;
                    }
                } else {
                    $outcomes[$key] = 'not_applicable';
                }
            }
        }

        if ($baseline === null) {
            return ['additions' => [], 'metadata' => null];
        }

        $receiver = ContractReceiver::forContract($contract, $this->mappings);
        /** @var list<array{path: list<string>, value: int, class: string, searchable: bool}> $leaves */
        $leaves = [];

        if ($receiver !== null && ! $receiver->isEnum) {
            $model = $baseline[$receiver->sampleKey()] ?? null;

            if ($model instanceof ValueObjectValue) {
                $this->collectLeaves($model, [$receiver->sampleKey()], true, $leaves);
            }
        }

        foreach ($contract->parameters as $parameter) {
            if ($parameter->type !== ExpressionType::ValueObject) {
                continue;
            }

            $model = $baseline[$parameter->name] ?? null;

            if ($model instanceof ValueObjectValue) {
                $this->collectLeaves($model, [$parameter->name], true, $leaves);
            }
        }

        $searchableLeaves = array_values(array_filter(
            $leaves,
            static fn(array $leaf): bool => $leaf['searchable'],
        ));

        if ($searchableLeaves === []) {
            return ['additions' => [], 'metadata' => null];
        }

        /** @var array<string, array<int, true>> $discardedValuesByPath */
        $discardedValuesByPath = [];

        foreach ($normalizedByIndex as $index => $normalized) {
            if (! isset($discardedIndices[$index])) {
                continue;
            }

            foreach ($searchableLeaves as $leaf) {
                $value = $this->integerLeafValueAt($normalized, $leaf['path']);

                if ($value !== null) {
                    $pathKey = $this->pathKey($leaf['path']);
                    $discardedValuesByPath[$pathKey][$value] = true;
                }
            }
        }

        $additions = [];
        /** @var array<string, true> $addedKeys */
        $addedKeys = [];
        $calls = 0;
        $fields = [];
        $aborted = false;

        foreach ($searchableLeaves as $leaf) {
            if ($aborted) {
                break;
            }

            $pathKey = $this->pathKey($leaf['path']);
            $baselineValue = $leaf['value'];
            $values = array_keys($discardedValuesByPath[$pathKey] ?? []);
            $upperValues = array_values(array_filter($values, static fn(int $value): bool => $value > $baselineValue));
            $lowerValues = array_values(array_filter($values, static fn(int $value): bool => $value < $baselineValue));
            rsort($upperValues, SORT_NUMERIC);
            sort($lowerValues, SORT_NUMERIC);

            $fieldMetadata = [
                'path' => $pathKey,
                'baseline' => $baselineValue,
                'lower' => null,
                'upper' => null,
            ];
            $searchedField = false;

            foreach ([
                ['values' => $upperValues, 'side' => 'upper'],
                ['values' => $lowerValues, 'side' => 'lower'],
            ] as $sideSpec) {
                $side = $sideSpec['side'];
                $candidateValues = $sideSpec['values'];
                $anchor = null;

                foreach (array_slice($candidateValues, 0, self::MAX_ANCHOR_ATTEMPTS_PER_SIDE) as $candidateValue) {
                    $candidate = $this->replaceIntegerLeaf($baseline, $leaf['path'], $candidateValue);
                    $key = $this->sampleKey($candidate);
                    $status = $this->probe(
                        $contract,
                        $receiver,
                        $candidate,
                        $key,
                        $outcomes,
                        $calls,
                    );

                    if ($status === 'refused') {
                        $anchor = $candidateValue;

                        break;
                    }

                    if ($status === 'accepted') {
                        break;
                    }

                    if ($status === 'error') {
                        $this->addSample($candidate, $key, $existingKeys, $addedKeys, $additions);
                        $aborted = true;

                        break;
                    }
                }

                if ($aborted) {
                    break;
                }

                if ($anchor === null) {
                    continue;
                }

                $searchedField = true;
                $probesBefore = $calls;
                $boundary = $this->halveToBoundary(
                    $contract,
                    $receiver,
                    $baseline,
                    $leaf['path'],
                    $baselineValue,
                    $anchor,
                    $side,
                    $outcomes,
                    $existingKeys,
                    $addedKeys,
                    $additions,
                    $calls,
                );

                if ($boundary === null) {
                    continue;
                }

                $acceptedBoundary = $side === 'upper' ? $boundary['lower'] : $boundary['upper'];
                $refusedBoundary = $side === 'upper' ? $boundary['upper'] : $boundary['lower'];
                $fieldMetadata[$side] = [
                    'accepted' => $acceptedBoundary,
                    'refused' => $refusedBoundary,
                    'probes' => $calls - $probesBefore,
                ];

                foreach ($this->boundaryNeighbourValues($acceptedBoundary, $refusedBoundary) as $neighbour) {
                    $candidate = $this->replaceIntegerLeaf($baseline, $leaf['path'], $neighbour);
                    $key = $this->sampleKey($candidate);
                    $this->addSample($candidate, $key, $existingKeys, $addedKeys, $additions);
                }
            }

            if ($searchedField || $fieldMetadata['lower'] !== null || $fieldMetadata['upper'] !== null) {
                $fields[] = $fieldMetadata;
            }
        }

        return [
            'additions' => $additions,
            'metadata' => [
                'performed' => true,
                'constructorCalls' => $calls,
                'maxHalvingStepsPerBound' => self::MAX_HALVING_STEPS_PER_BOUND,
                'fields' => $fields,
                'abortedOnError' => $aborted,
            ],
        ];
    }

    /**
     * @param  list<string>  $path
     * @param  list<array{path: list<string>, value: int, class: string, searchable: bool}>  $leaves
     */
    private function collectLeaves(ValueObjectValue $value, array $path, bool $searchable, array &$leaves): void
    {
        $class = $value->mapping->class;
        $leafSearchable = $searchable && ! $this->hasAttributeBounds($class);

        foreach ($value->mapping->fields as $field) {
            $fieldValue = $value->fields[$field->name] ?? null;
            $fieldPath = [...$path, $field->name];

            if ($field->type->kind === MappedTypeKind::Integer) {
                if (is_int($fieldValue)) {
                    $leaves[] = [
                        'path' => $fieldPath,
                        'value' => $fieldValue,
                        'class' => $class,
                        'searchable' => $leafSearchable,
                    ];
                }

                continue;
            }

            if ($field->type->kind === MappedTypeKind::ValueObject && $fieldValue instanceof ValueObjectValue) {
                $this->collectLeaves($fieldValue, $fieldPath, $leafSearchable, $leaves);
            }
        }
    }

    /**
     * True when the class (or a parent/trait) carries #[Invariant], or the
     * constructor carries #[Requires]. Those attribute bounds are used as they
     * are by input generation, without exploratory halving search.
     */
    private function hasAttributeBounds(string $class): bool
    {
        if (! class_exists($class) || enum_exists($class)) {
            return false;
        }

        $reflection = new ReflectionClass($class);
        $visited = [];

        if ($this->hasInvariantAttributeInHierarchy($reflection, $visited)) {
            return true;
        }

        $constructor = $reflection->getConstructor();

        return $constructor !== null && $this->methodHasAttribute($constructor, Requires::class);
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     * @param  array<string, true>  $visited
     */
    private function hasInvariantAttributeInHierarchy(ReflectionClass $reflection, array &$visited): bool
    {
        $name = $reflection->getName();

        if (isset($visited[$name])) {
            return false;
        }

        $visited[$name] = true;

        if ($this->reflectionHasAttribute($reflection, Invariant::class)) {
            return true;
        }

        foreach ($reflection->getTraits() as $trait) {
            if ($this->hasInvariantAttributeInHierarchy($trait, $visited)) {
                return true;
            }
        }

        $parent = $reflection->getParentClass();

        return $parent !== false && $this->hasInvariantAttributeInHierarchy($parent, $visited);
    }

    /**
     * @param  ReflectionClass<object>|ReflectionMethod  $reflection
     */
    private function reflectionHasAttribute(ReflectionClass|ReflectionMethod $reflection, string $attributeClass): bool
    {
        return $this->attributesContain($reflection->getAttributes(), $attributeClass);
    }

    private function methodHasAttribute(ReflectionMethod $method, string $attributeClass): bool
    {
        return $this->attributesContain($method->getAttributes(), $attributeClass);
    }

    /**
     * @param  list<\ReflectionAttribute<object>>  $attributes
     */
    private function attributesContain(array $attributes, string $attributeClass): bool
    {
        $expected = ltrim($attributeClass, '\\');

        foreach ($attributes as $attribute) {
            if (strcasecmp(ltrim($attribute->getName(), '\\'), $expected) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $baseline
     * @param  list<string>  $path
     * @param  array<string, string>  $outcomes
     * @param  list<array<string, mixed>>  $additions
     * @param  array<string, true>  $existingKeys
     * @param  array<string, true>  $addedKeys
     * @return array{lower: int, upper: int}|null
     */
    private function halveToBoundary(
        MethodContract $contract,
        ?ContractReceiver $receiver,
        array $baseline,
        array $path,
        int $baselineValue,
        int $anchor,
        string $side,
        array &$outcomes,
        array $existingKeys,
        array &$addedKeys,
        array &$additions,
        int &$calls,
    ): ?array {
        $accepted = $baselineValue;
        $refused = $anchor;
        $acceptedIsUpper = $side === 'upper';

        for ($step = 0; $step < self::MAX_HALVING_STEPS_PER_BOUND; $step++) {
            if ($acceptedIsUpper) {
                if ($this->isAdjacent($accepted, $refused)) {
                    return ['lower' => $accepted, 'upper' => $refused];
                }

                $mid = $this->midpoint($accepted, $refused);
            } else {
                if ($this->isAdjacent($refused, $accepted)) {
                    return ['lower' => $refused, 'upper' => $accepted];
                }

                $mid = $this->midpoint($refused, $accepted);
            }

            if (($acceptedIsUpper && ($mid <= $accepted || $mid >= $refused))
                || (! $acceptedIsUpper && ($mid <= $refused || $mid >= $accepted))) {
                return null;
            }

            $candidate = $this->replaceIntegerLeaf($baseline, $path, $mid);
            $key = $this->sampleKey($candidate);
            $status = $this->probe($contract, $receiver, $candidate, $key, $outcomes, $calls);

            if ($status === 'accepted') {
                $accepted = $mid;

                continue;
            }

            if ($status === 'refused') {
                $refused = $mid;

                continue;
            }

            if ($status === 'error') {
                $this->addSample($candidate, $key, $existingKeys, $addedKeys, $additions);
            }

            return null;
        }

        if ($acceptedIsUpper) {
            return $this->isAdjacent($accepted, $refused)
                ? ['lower' => $accepted, 'upper' => $refused]
                : null;
        }

        return $this->isAdjacent($refused, $accepted)
            ? ['lower' => $refused, 'upper' => $accepted]
            : null;
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @param  array<string, string>  $outcomes
     */
    private function probe(
        MethodContract $contract,
        ?ContractReceiver $receiver,
        array $normalized,
        string $key,
        array &$outcomes,
        int &$calls,
    ): string {
        if (isset($outcomes[$key])) {
            return $outcomes[$key];
        }

        if (! $this->requiresHold($contract, $normalized)) {
            $outcomes[$key] = 'not_applicable';

            return 'not_applicable';
        }

        $calls++;
        $status = 'accepted';

        try {
            if ($receiver !== null && ! $receiver->isEnum) {
                $model = $normalized[$receiver->sampleKey()] ?? null;

                if (! $model instanceof ValueObjectValue) {
                    throw new InvalidArgumentException('Receiver $this is not a mapped value-object value.');
                }

                $model->toObject($this->mappings);
            }

            foreach ($contract->parameters as $parameter) {
                if ($parameter->type !== ExpressionType::ValueObject) {
                    continue;
                }

                $model = $normalized[$parameter->name] ?? null;

                if (! $model instanceof ValueObjectValue) {
                    throw new InvalidArgumentException("Parameter \${$parameter->name} is not a mapped value-object value.");
                }

                $model->toObject($this->mappings);
            }
        } catch (Throwable $exception) {
            $status = $exception instanceof Exception ? 'refused' : 'error';
        }

        $outcomes[$key] = $status;

        return $status;
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function requiresHold(MethodContract $contract, array $normalized): bool
    {
        foreach ($contract->requires as $clause) {
            try {
                if ($this->semantics->evaluate($clause->expression, $normalized) !== true) {
                    return false;
                }
            } catch (Throwable) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, true>  $existingKeys
     * @param  array<string, true>  $addedKeys
     * @param  list<array<string, mixed>>  $additions
     */
    private function addSample(
        array $candidate,
        string $key,
        array $existingKeys,
        array &$addedKeys,
        array &$additions,
    ): void {
        if (isset($existingKeys[$key]) || isset($addedKeys[$key])) {
            return;
        }

        $addedKeys[$key] = true;
        $additions[] = $candidate;
    }

    /**
     * @return list<int>
     */
    private function boundaryNeighbourValues(int $accepted, int $refused): array
    {
        $values = [];

        foreach ([0, -1, 1, -self::MAX_NEIGHBOUR_DISTANCE, self::MAX_NEIGHBOUR_DISTANCE] as $delta) {
            $value = $this->addIntOffset($accepted, $delta);

            if ($value !== null) {
                $values[] = $value;
            }
        }

        $values[] = $refused;

        foreach ([-1, 1] as $delta) {
            $value = $this->addIntOffset($refused, $delta);

            if ($value !== null) {
                $values[] = $value;
            }
        }

        return array_values(array_unique($values));
    }

    private function addIntOffset(int $value, int $delta): ?int
    {
        if ($delta > 0) {
            if ($value > PHP_INT_MAX - $delta) {
                return null;
            }
        } elseif ($delta < 0) {
            if ($value < PHP_INT_MIN - $delta) {
                return null;
            }
        }

        return $value + $delta;
    }

    private function isAdjacent(int $low, int $high): bool
    {
        if ($low > $high) {
            return false;
        }

        return BigInteger::fromInt($high)
            ->subtract(BigInteger::fromInt($low))
            ->compareTo(BigInteger::fromInt(1)) <= 0;
    }

    private function midpoint(int $low, int $high): int
    {
        $sum = BigInteger::fromInt($low)->add(BigInteger::fromInt($high));
        $two = BigInteger::fromInt(2);
        $quotient = $sum->truncatedQuotient($two);

        if ($sum->isNegative() && ! $quotient->multiply($two)->equals($sum)) {
            $quotient = $quotient->subtract(BigInteger::fromInt(1));
        }

        return $quotient->toInt();
    }

    /**
     * @param  list<string>  $path
     */
    private function pathKey(array $path): string
    {
        return implode('.', $path);
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @param  list<string>  $path
     */
    private function integerLeafValueAt(array $normalized, array $path): ?int
    {
        $current = $normalized;

        foreach ($path as $part) {
            if ($current instanceof ValueObjectValue) {
                if (! array_key_exists($part, $current->fields)) {
                    return null;
                }

                $current = $current->fields[$part];

                continue;
            }

            if (is_array($current)) {
                if (! array_key_exists($part, $current)) {
                    return null;
                }

                $current = $current[$part];

                continue;
            }

            return null;
        }

        return is_int($current) ? $current : null;
    }

    /**
     * @param  list<string>  $path
     */
    private function replaceIntegerLeaf(mixed $value, array $path, int $newValue, int $depth = 0): mixed
    {
        if ($depth >= count($path)) {
            return $newValue;
        }

        $key = $path[$depth];

        if ($value instanceof ValueObjectValue) {
            $fields = $value->fields;
            $fields[$key] = $this->replaceIntegerLeaf($fields[$key] ?? null, $path, $newValue, $depth + 1);

            return new ValueObjectValue($value->mapping, $fields);
        }

        if (is_array($value)) {
            $copy = $value;
            $copy[$key] = $this->replaceIntegerLeaf($copy[$key] ?? null, $path, $newValue, $depth + 1);

            return $copy;
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $sample
     */
    private function sampleKey(array $sample): string
    {
        return json_encode(
            ContractSampleNormalizer::printableAssignments($sample),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
    }
}
