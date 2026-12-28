<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use InvalidArgumentException;
use Pest\Formal\Domain\EnumValue;
use Pest\Formal\Domain\MappedTypeKind;
use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Expression\ThisExpression;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BinaryOperator;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\FieldAccessExpression;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\MatchExpression;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableReference;
use Pest\Formal\Property\SatisfyingAssignmentSearch;
use Pest\Formal\Semantics\DeclaredSemantics;

/**
 * Deterministic seeded generator of concrete contract inputs that satisfy
 * Requires. Fixed candidates cover 0, 1, -1, PHP_INT_MIN, PHP_INT_MAX and the
 * integer literals/bounds named in Requires; a seeded pseudo-random phase
 * varies inputs; SatisfyingAssignmentSearch adds structurally derived values.
 *
 * @api
 */
final class ContractInputGenerator
{
    public const int DEFAULT_SEED = 0;

    public const int DEFAULT_RANDOM_SAMPLES = 48;

    private const int MAX_CARTESIAN_CANDIDATES = 1024;

    private ?ContractInvariants $contractInvariants = null;

    public function __construct(
        private readonly SatisfyingAssignmentSearch $search = new SatisfyingAssignmentSearch(),
        private readonly DeclaredSemantics $semantics = new DeclaredSemantics(),
        private readonly ?ValueObjectMappingRegistry $mappings = null,
    ) {}

    private function contractInvariants(): ContractInvariants
    {
        return $this->contractInvariants ??= new ContractInvariants($this->mappings, $this->semantics);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function generate(
        MethodContract $contract,
        int $seed = self::DEFAULT_SEED,
        int $randomSamples = self::DEFAULT_RANDOM_SAMPLES,
    ): array {
        if ($randomSamples < 0) {
            throw new InvalidArgumentException('Random sample count must not be negative.');
        }

        $receiver = ContractReceiver::forContract($contract, $this->mappings);
        $invariantInfo = $this->invariantConstraints($contract, $receiver);

        if ($this->contractHasValueObjects($contract) || ($receiver !== null && $receiver->hasFields())) {
            return $this->generateWithValueObjects($contract, $seed, $randomSamples, $receiver);
        }

        $bindings = [];

        if ($receiver !== null && $receiver->isEnum) {
            $bindings[] = new VariableBinding(
                ThisExpression::ASSIGNMENT_KEY,
                ExpressionType::Enum,
                $contract->source->span,
                $receiver->class,
            );
        }

        foreach ($contract->parameters as $parameter) {
            $bindings[] = new VariableBinding(
                $parameter->name,
                $parameter->type,
                $parameter->span,
                $parameter->enumClass,
            );
        }

        $assumption = $this->conjunction([
            ...array_map(
                static fn(ContractClause $clause): Expression => $clause->expression,
                $contract->requires,
            ),
            ...$invariantInfo['flattened'],
        ]);
        $property = new PropertySpecification(
            name: 'contract inputs for ' . $contract->target(),
            bindings: $bindings,
            assumption: $assumption,
            conclusion: new BooleanLiteral(true),
        );

        $literals = [];
        $this->collectIntegerLiterals($assumption, $literals);

        foreach ($contract->ensures as $clause) {
            $this->collectIntegerLiterals($clause->expression, $literals);
        }

        foreach ($contract->invariants as $invariant) {
            $this->collectIntegerLiterals($invariant->expression, $literals);
        }

        foreach ($invariantInfo['literals'] as $literalExpression) {
            $this->collectIntegerLiterals($literalExpression, $literals);
        }

        $pools = [];

        foreach ($bindings as $binding) {
            $pools[$binding->name] = $this->candidatePool($binding, $literals);
        }

        $this->expandSmallIntegerRanges($property, $pools);

        $results = [];
        $seen = [];
        $foundCandidates = [];

        foreach ($this->search->findAll($property, limit: 32) as $found) {
            $candidate = [];

            foreach ($bindings as $binding) {
                $value = $found[$binding->name] ?? null;
                $normalized = $this->normalizeFoundValue($binding, $value);

                if ($normalized === null) {
                    continue 2;
                }

                $candidate[$binding->name] = $normalized;
            }

            $foundCandidates[] = $candidate;
        }

        $baseline = $foundCandidates[0] ?? null;
        $systematic = $this->systematicCandidates($bindings, $pools, $baseline);

        foreach ($systematic as $candidate) {
            $this->acceptIfSatisfies($property, $candidate, $results, $seen, $receiver);
        }

        for ($index = 0; $index < $randomSamples; $index++) {
            $candidate = [];

            foreach ($bindings as $binding) {
                $candidate[$binding->name] = $this->randomValue($binding, $pools[$binding->name], $seed, $index);
            }

            $this->acceptIfSatisfies($property, $candidate, $results, $seen, $receiver);
        }

        foreach ($foundCandidates as $candidate) {
            $this->acceptIfSatisfies($property, $candidate, $results, $seen, $receiver);
        }

        return $results;
    }


    /**
     * Builds flattened invariant constraints (receiver, parameters, nested
     * value objects) and constructor Requires constraints (for objects built
     * through the constructor) for deterministic generation.
     *
     * @return array{flattened: list<Expression>, literals: list<Expression>}
     */
    private function invariantConstraints(MethodContract $contract, ?ContractReceiver $receiver): array
    {
        $roots = [];

        if (! $contract->isConstructor && $receiver !== null && ! $receiver->isEnum && $receiver->mapping !== null) {
            $roots[] = ['class' => $receiver->class, 'path' => ThisExpression::ASSIGNMENT_KEY];
        }

        foreach ($contract->parameters as $parameter) {
            if ($parameter->type === ExpressionType::ValueObject && $parameter->valueObjectClass !== null) {
                $roots[] = ['class' => $parameter->valueObjectClass, 'path' => $parameter->name];
            }
        }

        $expanded = [];
        $queue = $roots;
        $seenPaths = [];

        while ($queue !== []) {
            $root = array_shift($queue);
            $pathKey = $root['path'];

            if (isset($seenPaths[$pathKey])) {
                continue;
            }

            $seenPaths[$pathKey] = true;
            $expanded[] = $root;
            $mapping = ContractValueObjects::mappingFor($root['class'], $this->mappings);

            if ($mapping === null) {
                continue;
            }

            foreach ($mapping->fields as $field) {
                if ($field->type->kind !== MappedTypeKind::ValueObject || $field->type->className === null) {
                    continue;
                }

                $queue[] = [
                    'class' => $field->type->className,
                    'path' => $root['path'] . '.' . $field->name,
                ];
            }
        }

        $flattened = [];
        $literals = [];
        $helper = $this->contractInvariants();

        foreach ($expanded as $root) {
            $class = $root['class'];
            $path = $root['path'];
            $mapping = ContractValueObjects::mappingFor($class, $this->mappings);

            foreach ($helper->forClass($class) as $invariant) {
                $literals[] = $invariant->expression;
                $rebound = $helper->rebindThis($invariant->expression, $path, $class);
                $flattened[] = $this->flattenExpression($rebound);
            }

            if ($mapping !== null && $mapping->hasFactory()) {
                continue;
            }

            foreach ($this->constructorRequires($class) as $require) {
                $fieldMap = $helper->constructorFieldMap($class);
                $parameterToLeaf = [];

                foreach ($fieldMap['parameterToField'] as $parameterName => $fieldName) {
                    $parameterToLeaf[$parameterName] = $path . '.' . $fieldName;
                }

                $known = true;
                $rewritten = $helper->rewriteParametersToLeaves($require->expression, $parameterToLeaf, $known);

                if (! $known) {
                    throw new InvalidArgumentException(
                        "Constructor Requires for {$class} references a constructor parameter that is not mapped to a field; use promoted parameters or an explicit ValueObjectMapping so generated objects can satisfy it.",
                    );
                }

                $literals[] = $rewritten;
                $flattened[] = $this->flattenExpression($rewritten);
            }

            foreach ($this->constructorEnsures($class) as $ensure) {
                $literals[] = $ensure->expression;
            }
        }

        return ['flattened' => $flattened, 'literals' => $literals];
    }

    /**
     * @return list<ContractClause>
     */
    private function constructorRequires(string $class): array
    {
        $contract = $this->discoverConstructorContract($class);

        return $contract === null ? [] : $contract->requires;
    }

    /**
     * @return list<ContractClause>
     */
    private function constructorEnsures(string $class): array
    {
        $contract = $this->discoverConstructorContract($class);

        return $contract === null ? [] : $contract->ensures;
    }

    private function discoverConstructorContract(string $class): ?MethodContract
    {
        if (! class_exists($class) || enum_exists($class)) {
            return null;
        }

        $reflection = new \ReflectionClass($class);
        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            return null;
        }

        $hasContractAttribute = false;

        foreach ($constructor->getAttributes() as $attribute) {
            $name = ltrim($attribute->getName(), '\\');

            if (strcasecmp($name, Requires::class) === 0 || strcasecmp($name, Ensures::class) === 0) {
                $hasContractAttribute = true;

                break;
            }
        }

        if (! $hasContractAttribute) {
            return null;
        }

        return (new MethodContractDiscovery(mappings: $this->mappings))->discover($class, '__construct');
    }

    /**
     * Returns the size of the conservative finite cartesian domain described
     * by Requires for leaf bindings, or null when any leaf is unbounded. Used
     * to distinguish an exhaustively enumerated small domain from a sampled
     * check with too few inputs. @internal
     */
    public function finiteDomainSize(MethodContract $contract): ?int
    {
        $receiver = ContractReceiver::forContract($contract, $this->mappings);
        $registry = $this->mappings ?? new ValueObjectMappingRegistry();
        $leafBindings = [];
        $invariantInfo = $this->invariantConstraints($contract, $receiver);
        $assumptionExpression = $this->conjunction([
            ...array_map(
                static fn(ContractClause $clause): Expression => $clause->expression,
                $contract->requires,
            ),
            ...$invariantInfo['flattened'],
        ]);

        if ($receiver !== null) {
            if ($receiver->isEnum) {
                $leafBindings[] = new VariableBinding(
                    ThisExpression::ASSIGNMENT_KEY,
                    ExpressionType::Enum,
                    $contract->source->span,
                    $receiver->class,
                );
            } elseif ($receiver->mapping !== null) {
                $this->collectMappingLeafBindings(
                    $receiver->mapping,
                    ThisExpression::ASSIGNMENT_KEY,
                    $contract->source->span,
                    $registry,
                    $leafBindings,
                );
            }
        }

        foreach ($contract->parameters as $parameter) {
            if ($parameter->type === ExpressionType::ValueObject) {
                $this->collectLeafBindings(
                    $parameter->name,
                    (string) $parameter->valueObjectClass,
                    $parameter->span,
                    $registry,
                    $leafBindings,
                );

                continue;
            }

            $leafBindings[] = new VariableBinding(
                $parameter->name,
                $parameter->type,
                $parameter->span,
                $parameter->enumClass,
                $parameter->valueObjectClass,
            );
        }

        if ($leafBindings === []) {
            return 1;
        }

        $flattenedAssumption = $this->flattenExpression($assumptionExpression);
        $property = new PropertySpecification(
            name: 'contract domain for ' . $contract->target(),
            bindings: $leafBindings,
            assumption: $flattenedAssumption,
            conclusion: new BooleanLiteral(true),
        );
        $bounds = $this->search->finiteIntegerBounds($property);

        if ($bounds === null) {
            return null;
        }

        /** @var list<list<int|bool|\UnitEnum>> $valueSets */
        $valueSets = [];
        $total = 1;

        foreach ($leafBindings as $leaf) {
            if ($leaf->type === ExpressionType::Boolean) {
                $values = [false, true];
            } elseif ($leaf->type === ExpressionType::Enum) {
                $class = (string) $leaf->enumClass;
                $values = [];

                foreach ($class::cases() as $case) {
                    $values[] = $case;
                }
            } elseif ($leaf->type === ExpressionType::Integer) {
                $range = $bounds[$leaf->name] ?? null;

                if ($range === null) {
                    return null;
                }

                $span = BigInteger::fromInt($range['upper'])
                    ->subtract(BigInteger::fromInt($range['lower']))
                    ->add(BigInteger::fromInt(1));

                if ($span->compareTo(BigInteger::fromInt(1025)) > 0) {
                    return null;
                }

                $values = [];
                $count = $span->toInt();

                for ($offset = 0; $offset < $count; $offset++) {
                    $candidate = BigInteger::fromInt($range['lower'])->add(BigInteger::fromInt($offset))->toInt();
                    $values[] = $candidate;
                }
            } else {
                return null;
            }

            $count = count($values);

            if ($count === 0) {
                return 0;
            }

            if ($total > intdiv(1024, $count)) {
                return null;
            }

            $total *= $count;
            $valueSets[] = $values;
        }

        $names = [];

        foreach ($leafBindings as $leaf) {
            $names[] = $leaf->name;
        }

        $satisfying = 0;

        foreach ($this->cartesianValues($names, $valueSets, 0, []) as $assignment) {
            $replay = $this->semantics->tryReplay($property, $assignment);

            if ($replay->error === null && $replay->assumptionSatisfied) {
                $satisfying++;
            }
        }

        return $satisfying;
    }

    /**
     * @param  list<string>  $names
     * @param  list<list<int|bool|\UnitEnum>>  $valueSets
     * @param  array<string, int|bool|\UnitEnum>  $prefix
     * @return \Generator<int, array<string, int|bool|\UnitEnum>>
     */
    private function cartesianValues(array $names, array $valueSets, int $depth, array $prefix): \Generator
    {
        if ($depth >= count($valueSets)) {
            yield $prefix;

            return;
        }

        foreach ($valueSets[$depth] as $value) {
            $next = $prefix;
            $next[$names[$depth]] = $value;

            yield from $this->cartesianValues($names, $valueSets, $depth + 1, $next);
        }
    }

    private function contractHasValueObjects(MethodContract $contract): bool
    {
        foreach ($contract->parameters as $parameter) {
            if ($parameter->type === ExpressionType::ValueObject) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function generateWithValueObjects(
        MethodContract $contract,
        int $seed,
        int $randomSamples,
        ?ContractReceiver $receiver = null,
    ): array {
        $receiver ??= ContractReceiver::forContract($contract, $this->mappings);
        $registry = $this->mappings ?? new ValueObjectMappingRegistry();
        $bindings = [];
        $leafBindings = [];

        if ($receiver !== null) {
            if ($receiver->isEnum) {
                $binding = new VariableBinding(
                    ThisExpression::ASSIGNMENT_KEY,
                    ExpressionType::Enum,
                    $contract->source->span,
                    $receiver->class,
                );
                $bindings[] = $binding;
                $leafBindings[] = $binding;
            } else {
                $bindings[] = new VariableBinding(
                    ThisExpression::ASSIGNMENT_KEY,
                    ExpressionType::ValueObject,
                    $contract->source->span,
                    valueObjectClass: $receiver->class,
                );

                if ($receiver->mapping !== null) {
                    $this->collectMappingLeafBindings(
                        $receiver->mapping,
                        ThisExpression::ASSIGNMENT_KEY,
                        $contract->source->span,
                        $registry,
                        $leafBindings,
                    );
                }
            }
        }

        foreach ($contract->parameters as $parameter) {
            $bindings[] = new VariableBinding(
                $parameter->name,
                $parameter->type,
                $parameter->span,
                $parameter->enumClass,
                $parameter->valueObjectClass,
            );

            if ($parameter->type === ExpressionType::ValueObject) {
                $this->collectLeafBindings(
                    $parameter->name,
                    (string) $parameter->valueObjectClass,
                    $parameter->span,
                    $registry,
                    $leafBindings,
                );

                continue;
            }

            $leafBindings[] = new VariableBinding(
                $parameter->name,
                $parameter->type,
                $parameter->span,
                $parameter->enumClass,
            );
        }

        $invariantInfo = $this->invariantConstraints($contract, $receiver);
        $assumption = $this->conjunction(array_map(
            static fn(ContractClause $clause): Expression => $clause->expression,
            $contract->requires,
        ));
        $property = new PropertySpecification(
            name: 'contract inputs for ' . $contract->target(),
            bindings: $bindings,
            assumption: $assumption,
            conclusion: new BooleanLiteral(true),
        );
        $flattenedRequires = $this->flattenExpression($assumption);
        $flattenedAssumption = $this->conjunction([
            $flattenedRequires,
            ...$invariantInfo['flattened'],
        ]);
        $searchProperty = new PropertySpecification(
            name: 'contract inputs for ' . $contract->target(),
            bindings: $leafBindings,
            assumption: $flattenedAssumption,
            conclusion: new BooleanLiteral(true),
        );
        $literals = [];
        $this->collectIntegerLiterals($flattenedAssumption, $literals);

        foreach ($contract->ensures as $clause) {
            $this->collectIntegerLiterals($clause->expression, $literals);
        }

        foreach ($contract->invariants as $invariant) {
            $this->collectIntegerLiterals($invariant->expression, $literals);
        }

        foreach ($invariantInfo['literals'] as $literalExpression) {
            $this->collectIntegerLiterals($literalExpression, $literals);
        }

        $pools = [];

        foreach ($leafBindings as $leaf) {
            $pools[$leaf->name] = $this->candidatePool($leaf, $literals);
        }

        $this->expandSmallIntegerRanges($searchProperty, $pools);

        $foundFlat = [];

        foreach ($this->search->findAll($searchProperty, limit: 32) as $found) {
            $candidate = [];

            foreach ($leafBindings as $leaf) {
                $value = $found[$leaf->name] ?? null;
                $normalized = $this->normalizeFoundValue($leaf, $value);

                if ($normalized === null) {
                    continue 2;
                }

                $candidate[$leaf->name] = $normalized;
            }

            $foundFlat[] = $candidate;
        }

        $baseline = $foundFlat[0] ?? null;
        $results = [];
        $seen = [];

        foreach ($this->systematicCandidates($leafBindings, $pools, $baseline) as $flat) {
            $this->acceptFlatIfSatisfies($contract, $property, $searchProperty, $flat, $registry, $results, $seen, $receiver);
        }

        for ($index = 0; $index < $randomSamples; $index++) {
            $flat = [];

            foreach ($leafBindings as $leaf) {
                $flat[$leaf->name] = $this->randomValue(
                    $leaf,
                    $pools[$leaf->name],
                    $seed,
                    $index,
                );
            }

            $this->acceptFlatIfSatisfies($contract, $property, $searchProperty, $flat, $registry, $results, $seen, $receiver);
        }

        foreach ($foundFlat as $flat) {
            $this->acceptFlatIfSatisfies($contract, $property, $searchProperty, $flat, $registry, $results, $seen, $receiver);
        }

        return $results;
    }

    /**
     * @param  list<VariableBinding>  $leafBindings
     */
    private function collectLeafBindings(
        string $prefix,
        string $class,
        ?\Pest\Formal\Expression\SourceSpan $span,
        ValueObjectMappingRegistry $mappings,
        array &$leafBindings,
    ): void {
        $mapping = ContractValueObjects::mappingFor($class, $mappings);

        if ($mapping === null) {
            throw new InvalidArgumentException("Value-object type {$class} is not explicitly mapped; register a ValueObjectMapping before generating inputs.");
        }

        $this->collectMappingLeafBindings($mapping, $prefix, $span, $mappings, $leafBindings);
    }

    /**
     * @param  list<VariableBinding>  $leafBindings
     */
    private function collectMappingLeafBindings(
        ValueObjectMapping $mapping,
        string $prefix,
        ?\Pest\Formal\Expression\SourceSpan $span,
        ValueObjectMappingRegistry $mappings,
        array &$leafBindings,
    ): void {
        foreach ($mapping->fields as $field) {
            $path = $prefix . '.' . $field->name;

            if ($field->type->kind === MappedTypeKind::ValueObject) {
                $nested = ContractValueObjects::mappingFor((string) $field->type->className, $mappings);

                if ($nested === null) {
                    throw new InvalidArgumentException("Value-object type {$field->type->className} is not explicitly mapped; register a ValueObjectMapping before generating inputs.");
                }

                $this->collectMappingLeafBindings($nested, $path, $span, $mappings, $leafBindings);

                continue;
            }

            $leafBindings[] = new VariableBinding(
                $path,
                $this->expressionTypeFor($field->type->kind, "{$mapping->class}.{$field->name}"),
                $span,
                $field->type->kind === MappedTypeKind::Enum ? $field->type->className : null,
            );
        }
    }

    private function expressionTypeFor(MappedTypeKind $kind, string $field): ExpressionType
    {
        return match ($kind) {
            MappedTypeKind::Integer => ExpressionType::Integer,
            MappedTypeKind::Boolean => ExpressionType::Boolean,
            MappedTypeKind::Enum => ExpressionType::Enum,
            MappedTypeKind::ValueObject => throw new InvalidArgumentException("Mapped field {$field} is not a scalar or enum leaf."),
        };
    }

    private function flattenExpression(Expression $expression): Expression
    {
        if ($expression instanceof FieldAccessExpression) {
            return new VariableReference(
                $this->flattenedPath($expression),
                $expression->type,
                $expression->span(),
                $expression->enumClass,
                $expression->valueObjectClass,
            );
        }

        if ($expression instanceof BinaryExpression) {
            return new BinaryExpression(
                $expression->operator,
                $this->flattenExpression($expression->left),
                $this->flattenExpression($expression->right),
                $expression->span(),
            );
        }

        if ($expression instanceof MatchExpression) {
            $arms = [];

            foreach ($expression->arms as $arm) {
                $arms[] = new \Pest\Formal\Expression\MatchArm(
                    $arm->cases,
                    $this->flattenExpression($arm->result),
                    $arm->span,
                );
            }

            return new MatchExpression(
                $this->flattenExpression($expression->subject),
                $arms,
                $expression->span,
            );
        }

        if ($expression instanceof VariableReference && $expression->type === ExpressionType::ValueObject) {
            throw new InvalidArgumentException(
                "Value-object parameter \${$expression->name} cannot be used without mapped field access in Requires.",
            );
        }

        if ($expression instanceof ThisExpression && $expression->type === ExpressionType::ValueObject) {
            throw new InvalidArgumentException(
                'The receiver $this cannot be used without mapped field access in Requires.',
            );
        }

        return $expression;
    }

    private function flattenedPath(Expression $expression): string
    {
        if ($expression instanceof VariableReference) {
            return $expression->name;
        }

        if ($expression instanceof ThisExpression) {
            return ThisExpression::ASSIGNMENT_KEY;
        }

        if ($expression instanceof FieldAccessExpression) {
            return $this->flattenedPath($expression->object) . '.' . ($expression->runtimeFieldName ?? $expression->fieldName);
        }

        throw new InvalidArgumentException('Requires field access must be rooted at a contract parameter or $this.');
    }

    /**
     * @param  array<string, int|bool|\UnitEnum>  $flat
     * @param  list<array<string, mixed>>  $results
     * @param  array<string, true>  $seen
     */
    private function acceptFlatIfSatisfies(
        MethodContract $contract,
        PropertySpecification $property,
        PropertySpecification $flatProperty,
        array $flat,
        ValueObjectMappingRegistry $mappings,
        array &$results,
        array &$seen,
        ?ContractReceiver $receiver = null,
    ): void {
        $flatReplay = $this->semantics->tryReplay($flatProperty, $flat);

        if ($flatReplay->error !== null || ! $flatReplay->assumptionSatisfied) {
            return;
        }

        $sample = [];

        if ($receiver !== null) {
            if ($receiver->isEnum) {
                if (! array_key_exists(ThisExpression::ASSIGNMENT_KEY, $flat)) {
                    return;
                }

                $sample[ThisExpression::ASSIGNMENT_KEY] = $flat[ThisExpression::ASSIGNMENT_KEY];
            } elseif ($receiver->mapping !== null) {
                $sample[ThisExpression::ASSIGNMENT_KEY] = $this->buildMappingArray(
                    $receiver->mapping,
                    ThisExpression::ASSIGNMENT_KEY,
                    $flat,
                    $mappings,
                );
            } else {
                $sample[ThisExpression::ASSIGNMENT_KEY] = [];
            }
        }

        foreach ($contract->parameters as $parameter) {
            if ($parameter->type === ExpressionType::ValueObject) {
                $sample[$parameter->name] = $this->buildValueObjectArray(
                    (string) $parameter->valueObjectClass,
                    $parameter->name,
                    $flat,
                    $mappings,
                );

                continue;
            }

            if (! array_key_exists($parameter->name, $flat)) {
                return;
            }

            $sample[$parameter->name] = $flat[$parameter->name];
        }

        try {
            $normalized = ContractSampleNormalizer::normalize($contract, $sample, $mappings);
        } catch (InvalidArgumentException) {
            return;
        }

        $key = json_encode(ContractSampleNormalizer::printableAssignments($normalized), JSON_THROW_ON_ERROR);

        if (isset($seen[$key])) {
            return;
        }

        $replay = $this->semantics->tryReplay($property, $normalized);

        if ($replay->error !== null || ! $replay->assumptionSatisfied) {
            return;
        }

        $seen[$key] = true;
        $results[] = $sample;
    }

    /**
     * @param  array<string, int|bool|\UnitEnum>  $flat
     * @return array<string, mixed>
     */
    private function buildValueObjectArray(
        string $class,
        string $prefix,
        array $flat,
        ValueObjectMappingRegistry $mappings,
    ): array {
        $mapping = ContractValueObjects::mappingFor($class, $mappings);

        if (! $mapping instanceof ValueObjectMapping) {
            throw new InvalidArgumentException("Value-object type {$class} is not explicitly mapped.");
        }

        return $this->buildMappingArray($mapping, $prefix, $flat, $mappings);
    }

    /**
     * @param  array<string, int|bool|\UnitEnum>  $flat
     * @return array<string, mixed>
     */
    private function buildMappingArray(
        ValueObjectMapping $mapping,
        string $prefix,
        array $flat,
        ValueObjectMappingRegistry $mappings,
    ): array {
        $fields = [];

        foreach ($mapping->fields as $field) {
            $path = $prefix . '.' . $field->name;

            if ($field->type->kind === MappedTypeKind::ValueObject) {
                $nested = ContractValueObjects::mappingFor((string) $field->type->className, $mappings);

                if ($nested === null) {
                    throw new InvalidArgumentException("Value-object type {$field->type->className} is not explicitly mapped.");
                }

                $fields[$field->name] = $this->buildMappingArray($nested, $path, $flat, $mappings);

                continue;
            }

            if (! array_key_exists($path, $flat)) {
                throw new InvalidArgumentException("Missing generated value for mapped field {$path}.");
            }

            $fields[$field->name] = $flat[$path];
        }

        return $fields;
    }

    /**
     * Enumerates small bounded integer ranges derived from the assumption so
     * exhaustive finite domains and constructor/Requires bounds are covered.
     *
     * @param  array<string, list<int|bool|\UnitEnum>>  $pools
     */
    private function expandSmallIntegerRanges(PropertySpecification $property, array &$pools): void
    {
        $bounds = $this->search->finiteIntegerBounds($property);

        if ($bounds === null) {
            return;
        }

        foreach ($property->bindings as $binding) {
            if ($binding->type !== ExpressionType::Integer) {
                continue;
            }

            $range = $bounds[$binding->name] ?? null;

            if ($range === null) {
                continue;
            }

            $span = BigInteger::fromInt($range['upper'])
                ->subtract(BigInteger::fromInt($range['lower']))
                ->add(BigInteger::fromInt(1));

            if ($span->compareTo(BigInteger::fromInt(256)) > 0) {
                continue;
            }

            $existing = [];

            foreach ($pools[$binding->name] as $value) {
                if (is_int($value)) {
                    $existing[$value] = true;
                }
            }

            $count = $span->toInt();

            for ($offset = 0; $offset < $count; $offset++) {
                $value = BigInteger::fromInt($range['lower'])
                    ->add(BigInteger::fromInt($offset))
                    ->toInt();

                if (! isset($existing[$value])) {
                    $existing[$value] = true;
                    $pools[$binding->name][] = $value;
                }
            }
        }
    }

    /**
     * @param  list<VariableBinding>  $bindings
     * @param  array<string, list<int|bool|\UnitEnum>>  $pools
     * @param  array<string, int|bool|\UnitEnum>|null  $satisfyingBaseline
     * @return list<array<string, int|bool|\UnitEnum>>
     */
    private function systematicCandidates(array $bindings, array $pools, ?array $satisfyingBaseline = null): array
    {
        if ($bindings === []) {
            return [[]];
        }

        $product = 1;

        foreach ($bindings as $binding) {
            $product *= max(1, count($pools[$binding->name]));

            if ($product > self::MAX_CARTESIAN_CANDIDATES) {
                break;
            }
        }

        if ($product <= self::MAX_CARTESIAN_CANDIDATES) {
            return $this->cartesianProduct($bindings, $pools, 0, []);
        }

        $candidates = [];
        $baseline = [];

        foreach ($bindings as $binding) {
            $baseline[$binding->name] = $satisfyingBaseline[$binding->name] ?? $pools[$binding->name][0];
        }

        $candidates[] = $baseline;

        foreach ($bindings as $binding) {
            foreach ($pools[$binding->name] as $value) {
                $candidate = $baseline;
                $candidate[$binding->name] = $value;
                $candidates[] = $candidate;
            }
        }

        return $candidates;
    }

    /**
     * @param  list<VariableBinding>  $bindings
     * @param  array<string, list<int|bool|\UnitEnum>>  $pools
     * @param  array<string, int|bool|\UnitEnum>  $prefix
     * @return list<array<string, int|bool|\UnitEnum>>
     */
    private function cartesianProduct(array $bindings, array $pools, int $depth, array $prefix): array
    {
        if ($depth >= count($bindings)) {
            return [$prefix];
        }

        $binding = $bindings[$depth];
        $candidates = [];

        foreach ($pools[$binding->name] as $value) {
            $next = $prefix;
            $next[$binding->name] = $value;
            $candidates = [...$candidates, ...$this->cartesianProduct($bindings, $pools, $depth + 1, $next)];
        }

        return $candidates;
    }

    /**
     * @param  list<BigInteger>  $literals
     * @return list<int|bool|\UnitEnum>
     */
    private function candidatePool(VariableBinding $binding, array $literals): array
    {
        if ($binding->type === ExpressionType::Boolean) {
            return [false, true];
        }

        if ($binding->type === ExpressionType::Enum) {
            $values = [];
            $class = (string) $binding->enumClass;

            foreach ($class::cases() as $case) {
                $values[] = $case;
            }

            return $values;
        }

        $raw = [0, 1, -1, PHP_INT_MIN, PHP_INT_MAX, 2, -2];
        $one = BigInteger::fromInt(1);

        foreach ($literals as $literal) {
            foreach ([
                $literal,
                $literal->subtract($one),
                $literal->add($one),
                $literal->negate(),
            ] as $candidate) {
                $int = $this->toIntOrNull($candidate);

                if ($int !== null) {
                    $raw[] = $int;
                }
            }
        }

        $values = [];
        $seen = [];

        foreach ($raw as $value) {
            $key = (string) $value;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $values[] = $value;
        }

        return $values;
    }

    /**
     * @param  list<int|bool|\UnitEnum>  $pool
     */
    private function randomValue(
        VariableBinding $binding,
        array $pool,
        int $seed,
        int $sample,
        bool $allowExtremes = true,
    ): int|bool|\UnitEnum {
        if ($binding->type === ExpressionType::Boolean) {
            return $this->deterministicIndex($seed, "{$sample}:{$binding->name}:bool", 2) === 1;
        }

        if ($binding->type === ExpressionType::Enum) {
            return $pool[$this->deterministicIndex($seed, "{$sample}:{$binding->name}:enum", count($pool))];
        }

        $mode = $this->deterministicIndex($seed, "{$sample}:{$binding->name}:mode", $allowExtremes ? 4 : 2);

        if ($mode === 0) {
            return $pool[$this->deterministicIndex($seed, "{$sample}:{$binding->name}:pool", count($pool))];
        }

        if ($mode === 1) {
            $small = $this->deterministicIndex($seed, "{$sample}:{$binding->name}:small", 2001) - 1000;

            return $small;
        }

        if ($mode === 2) {
            return PHP_INT_MIN + $this->deterministicIndex($seed, "{$sample}:{$binding->name}:min", 1001);
        }

        return PHP_INT_MAX - $this->deterministicIndex($seed, "{$sample}:{$binding->name}:max", 1001);
    }

    private function deterministicIndex(int $seed, string $label, int $modulo): int
    {
        if ($modulo <= 1) {
            return 0;
        }

        $hash = hash('sha256', $seed . ':' . $label);
        $value = (int) hexdec(substr($hash, 0, 6));

        return $value % $modulo;
    }

    /**
     * @param  array<string, int|bool|\UnitEnum>  $candidate
     * @param  list<array<string, mixed>>  $results
     * @param  array<string, true>  $seen
     */
    private function acceptIfSatisfies(
        PropertySpecification $property,
        array $candidate,
        array &$results,
        array &$seen,
        ?ContractReceiver $receiver = null,
    ): void {
        $key = $this->assignmentKey($property->bindings, $candidate);

        if (isset($seen[$key])) {
            return;
        }

        $replay = $this->semantics->tryReplay($property, $candidate);

        if ($replay->error !== null || ! $replay->assumptionSatisfied) {
            return;
        }

        if ($receiver !== null && ! $receiver->isEnum && ! array_key_exists($receiver->sampleKey(), $candidate)) {
            $candidate[$receiver->sampleKey()] = [];
        }

        $seen[$key] = true;
        $results[] = $candidate;
    }

    /**
     * @param  list<VariableBinding>  $bindings
     * @param  array<string, int|bool|\UnitEnum>  $candidate
     */
    private function assignmentKey(array $bindings, array $candidate): string
    {
        $parts = [];

        foreach ($bindings as $binding) {
            $value = $candidate[$binding->name] ?? null;

            if (is_int($value)) {
                $parts[] = $binding->name . '=i:' . $value;
            } elseif (is_bool($value)) {
                $parts[] = $binding->name . '=b:' . ($value ? '1' : '0');
            } elseif ($value instanceof \UnitEnum) {
                $parts[] = $binding->name . '=e:' . $value::class . '::' . $value->name;
            } else {
                $parts[] = $binding->name . '=?:' . get_debug_type($value);
            }
        }

        return implode('|', $parts);
    }

    private function normalizeFoundValue(VariableBinding $binding, mixed $value): int|bool|\UnitEnum|null
    {
        if ($binding->type === ExpressionType::Integer) {
            if ($value instanceof BigInteger) {
                return $this->toIntOrNull($value);
            }

            return is_int($value) ? $value : null;
        }

        if ($binding->type === ExpressionType::Boolean) {
            return is_bool($value) ? $value : null;
        }

        if ($value instanceof EnumValue) {
            $class = (string) $binding->enumClass;

            foreach ($class::cases() as $case) {
                if ($case->name === $value->caseName) {
                    return $case;
                }
            }
        }

        if ($value instanceof \UnitEnum && $value::class === $binding->enumClass) {
            return $value;
        }

        return null;
    }

    private function toIntOrNull(BigInteger $value): ?int
    {
        try {
            return $value->toInt();
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param  list<Expression>  $expressions
     */
    private function conjunction(array $expressions): Expression
    {
        if ($expressions === []) {
            return new BooleanLiteral(true);
        }

        $result = array_shift($expressions);

        foreach ($expressions as $expression) {
            $result = new BinaryExpression(BinaryOperator::And, $result, $expression);
        }

        return $result;
    }

    /**
     * @param  list<BigInteger>  $literals
     */
    private function collectIntegerLiterals(Expression $expression, array &$literals): void
    {
        if ($expression instanceof IntegerLiteral) {
            $literals[] = BigInteger::fromInt($expression->value);

            return;
        }

        if ($expression instanceof BinaryExpression) {
            $this->collectIntegerLiterals($expression->left, $literals);
            $this->collectIntegerLiterals($expression->right, $literals);

            return;
        }

        if ($expression instanceof MatchExpression) {
            $this->collectIntegerLiterals($expression->subject, $literals);

            foreach ($expression->arms as $arm) {
                $this->collectIntegerLiterals($arm->result, $literals);
            }
        }
    }
}
