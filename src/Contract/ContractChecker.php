<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Closure;
use InvalidArgumentException;
use Pest\Formal\Counterexample\MinimizationBudget;
use Pest\Formal\Counterexample\MinimizationResult;
use Pest\Formal\Counterexample\WitnessMinimizer;
use Pest\Formal\Domain\MappedTypeKind;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Domain\ValueObjectValue;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BinaryOperator;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Report\ContractEvidence;
use Pest\Formal\Report\ContractEvidenceReporter;
use Pest\Formal\Semantics\SemanticReplay;
use Pest\Formal\Source\PhpTargetPlatform;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Witness\ReproducibilityMetadata;
use Pest\Formal\Witness\Witness;
use ReflectionClass;
use ReflectionMethod;

/**
 * Generates deterministic inputs for a method contract, executes the real PHP
 * method, checks Ensures as sampled evidence and shrinks a failing input with
 * the existing witness minimizer while preserving the failure.
 *
 * This is a test, not a proof. The method must be free of side effects because
 * it is called many times, and the contract may repeat the body's mistakes.
 *
 * @api
 */
final class ContractChecker
{
    private readonly MethodContractDiscovery $discovery;

    private readonly ContractInputGenerator $generator;

    private readonly ContractEvidenceReporter $reporter;

    private readonly WitnessMinimizer $minimizer;

    private readonly ?ValueObjectMappingRegistry $mappings;

    public function __construct(
        ?MethodContractDiscovery $discovery = null,
        ?ContractInputGenerator $generator = null,
        ?ContractEvidenceReporter $reporter = null,
        ?WitnessMinimizer $minimizer = null,
        ?ValueObjectMappingRegistry $mappings = null,
    ) {
        $effectiveMappings = $mappings ?? $discovery?->mappings();
        $this->mappings = $effectiveMappings;
        $this->discovery = $discovery ?? new MethodContractDiscovery(mappings: $effectiveMappings);
        $this->generator = $generator ?? new ContractInputGenerator(mappings: $effectiveMappings);
        $this->reporter = $reporter ?? new ContractEvidenceReporter(mappings: $effectiveMappings);
        $this->minimizer = $minimizer ?? new WitnessMinimizer();
    }

    /**
     * @param  array<array-key, mixed>  $extraInputs
     */
    public function check(
        string $class,
        string $method,
        int $seed = ContractInputGenerator::DEFAULT_SEED,
        array $extraInputs = [],
    ): ContractCheckResult {
        $contract = $this->discovery->discover($class, $method);

        if (! class_exists($class) && ! enum_exists($class)) {
            throw new ContractCheckRefused("Contract check for {$class}::{$method} refused: class {$class} was not found.");
        }

        $reflectionMethod = new ReflectionMethod($class, $method);

        if (! $reflectionMethod->isPublic()) {
            throw new ContractCheckRefused("Contract check for {$class}::{$method} refused: the method must be public.");
        }

        $reflectionClass = new ReflectionClass($class);

        if ($reflectionClass->isInterface() || $reflectionClass->isAbstract() || $reflectionClass->isTrait()) {
            throw new ContractCheckRefused("Contract check for {$class}::{$method} refused: {$class} cannot be instantiated.");
        }

        if ($contract->isConstructor) {
            $constructor = $reflectionClass->getConstructor();

            if ($constructor === null) {
                throw new ContractCheckRefused("Contract check for {$class}::{$method} refused: {$class} has no constructor.");
            }

            $constructorCall = static function (mixed ...$arguments) use ($class): object {
                /** @var class-string $class */
                return new $class(...$arguments);
            };

            return $this->checkContract($contract, Closure::fromCallable($constructorCall), $seed, $extraInputs);
        }

        if ($reflectionMethod->isStatic()) {
            /** @var callable $callable */
            $callable = [$class, $method];

            return $this->checkContract($contract, Closure::fromCallable($callable), $seed, $extraInputs);
        }

        $receiverMethod = static function (object $receiver, mixed ...$arguments) use ($method): mixed {
            /** @var callable $callable */
            $callable = [$receiver, $method];

            return Closure::fromCallable($callable)(...$arguments);
        };
        $methodStub = static function (mixed ...$arguments) use ($class, $method): mixed {
            throw new ContractCheckRefused("Contract check for {$class}::{$method} requires a receiver object for \$this.");
        };

        return $this->checkContract($contract, $methodStub, $seed, $extraInputs, $receiverMethod);
    }

    /**
     * @param  Closure(mixed...): mixed  $method
     * @param  array<array-key, mixed>  $extraInputs
     * @param  (Closure(object, mixed...): mixed)|null  $receiverMethod
     */
    public function checkContract(
        MethodContract $contract,
        Closure $method,
        int $seed = ContractInputGenerator::DEFAULT_SEED,
        array $extraInputs = [],
        ?Closure $receiverMethod = null,
    ): ContractCheckResult {
        if (! $contract->isConstructor && $contract->ensures === []) {
            throw new ContractCheckRefused(sprintf(
                'Contract check for %s refused: the contract has no Ensures clause, so there is nothing to check.',
                $contract->target(),
            ));
        }

        if ($contract->isConstructor && $contract->ensures === [] && $contract->requires === [] && $contract->invariants === []) {
            throw new ContractCheckRefused(sprintf(
                'Contract check for %s refused: the constructor has no Ensures/Requires clause and the class has no invariant, so there is nothing to check.',
                $contract->target(),
            ));
        }

        $generated = $this->generator->generate($contract, $seed);
        $samples = $generated;

        foreach ($extraInputs as $index => $input) {
            if (! is_array($input)) {
                throw new InvalidArgumentException("checkContract() extra input at index {$index} must be an associative array of parameter assignments.");
            }

            $samples[] = ContractSampleNormalizer::normalize($contract, $input, $this->mappings);
        }

        $generatedCount = count($generated);
        $extraAssumptions = [
            'checkContract(): deterministic generated inputs (seed ' . $seed . ')',
            'sampled PHP test evidence only; not a proof',
        ];
        $inputCount = count($samples);
        $evidence = $this->reporter->sampledPhpCheck(
            $contract,
            $method,
            $samples,
            $extraAssumptions,
            null,
            $seed,
            $inputCount,
            $receiverMethod,
        );
        $boundSearchMetadata = null;

        if ($evidence->status !== VerificationOutcomeStatus::Refuted) {
            $constructionDiscards = 0;

            foreach ($evidence->details['discarded'] ?? [] as $discarded) {
                if (is_array($discarded) && ($discarded['kind'] ?? null) === 'construction') {
                    $constructionDiscards++;
                }
            }

            if ($constructionDiscards > 0) {
                $search = (new ContractBoundarySearch(mappings: $this->mappings))->search(
                    $contract,
                    $samples,
                    $evidence->details,
                );
                $boundSearchMetadata = $search['metadata'];
                $additional = $search['additions'];

                if ($additional !== []) {
                    $samples = [...$samples, ...$additional];
                    $generatedCount += count($additional);
                    $inputCount = count($samples);
                    $evidence = $this->reporter->sampledPhpCheck(
                        $contract,
                        $method,
                        $samples,
                        $extraAssumptions,
                        null,
                        $seed,
                        $inputCount,
                        $receiverMethod,
                    );
                }
            }
        }

        $inputCount = count($samples);
        $minimization = null;

        if ($evidence->status === VerificationOutcomeStatus::Refuted) {
            $minimization = $this->minimizeFailure($contract, $method, $evidence, $seed, $receiverMethod);
            $evidence = $this->minimizedEvidence(
                $contract,
                $method,
                $evidence,
                $minimization,
                $extraAssumptions,
                $seed,
                $inputCount,
                $receiverMethod,
            );
        }

        if ($boundSearchMetadata !== null) {
            $evidence = new ContractEvidence(
                kind: $evidence->kind,
                status: $evidence->status,
                contract: $evidence->contract,
                assumptions: $evidence->assumptions,
                summary: $evidence->summary,
                failureLocation: $evidence->failureLocation,
                experimental: $evidence->experimental,
                details: [...$evidence->details, 'boundSearch' => $boundSearchMetadata],
            );
        }

        return new ContractCheckResult(
            contract: $contract,
            evidence: $evidence,
            seed: $seed,
            generatedInputs: $generatedCount,
            inputCount: $inputCount,
            minimization: $minimization,
        );
    }

    public function methodCallable(string $class, string $method): Closure
    {
        if (! class_exists($class)) {
            throw new ContractCheckRefused("Contract check for {$class}::{$method} refused: class {$class} was not found.");
        }

        $reflectionMethod = new ReflectionMethod($class, $method);

        if (! $reflectionMethod->isPublic()) {
            throw new ContractCheckRefused("Contract check for {$class}::{$method} refused: the method must be public.");
        }

        if ($reflectionMethod->isStatic()) {
            /** @var callable $callable */
            $callable = [$class, $method];

            return Closure::fromCallable($callable);
        }

        $reflectionClass = new ReflectionClass($class);

        if (! $reflectionClass->isInstantiable()) {
            throw new ContractCheckRefused("Contract check for {$class}::{$method} refused: {$class} cannot be instantiated.");
        }

        $constructor = $reflectionClass->getConstructor();

        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            throw new ContractCheckRefused(
                "Contract check for {$class}::{$method} refused: {$class} has a constructor with required parameters.",
            );
        }

        $instance = $reflectionClass->newInstance();
        /** @var callable $callable */
        $callable = [$instance, $method];

        return Closure::fromCallable($callable);
    }

    private function minimizeFailure(
        MethodContract $contract,
        Closure $method,
        ContractEvidence $evidence,
        int $seed,
        ?Closure $receiverMethod = null,
    ): MinimizationResult {
        $failure = $evidence->details['failure'] ?? [];
        $rawAssignments = is_array($failure) && is_array($failure['assignments'] ?? null)
            ? $failure['assignments']
            : [];
        $normalized = ContractSampleNormalizer::normalize($contract, $rawAssignments, $this->mappings);
        $receiver = ContractReceiver::forContract($contract, $this->mappings);

        if ($receiver !== null && ! $receiver->isNontrivial()) {
            unset($normalized[$receiver->sampleKey()]);
        }

        $originalKind = is_array($failure) ? ($failure['kind'] ?? null) : null;
        $originalClause = is_array($failure) ? ($failure['clause'] ?? null) : null;

        if ($this->contractNeedsStructuredMinimization($contract, $receiver)) {
            return $this->minimizeValueObjectFailure(
                $contract,
                $method,
                $normalized,
                $seed,
                $originalKind,
                $originalClause,
                $receiver,
                $receiverMethod,
            );
        }

        $bindings = [];
        $requires = [];

        foreach ($contract->parameters as $parameter) {
            $bindings[] = new VariableBinding(
                $parameter->name,
                $parameter->type,
                $parameter->span,
                $parameter->enumClass,
            );
        }

        foreach ($contract->requires as $clause) {
            $requires[] = $clause->expression;
        }

        $property = new PropertySpecification(
            name: 'checkContract failure for ' . $contract->target(),
            bindings: $bindings,
            assumption: $this->conjunction($requires),
            conclusion: new BooleanLiteral(false),
        );
        $witness = Witness::forProperty(
            $property,
            $normalized,
            new ReproducibilityMetadata(
                generator: 'pest-formal-check-contract',
                targetPlatform: PhpTargetPlatform::TARGET,
                seed: $seed,
                options: ['contract' => $contract->fingerprint()],
            ),
        );

        $preserve = function (array $trial, SemanticReplay $replay) use (
            $contract,
            $method,
            $originalKind,
            $originalClause,
            $receiverMethod,
        ): bool {
            $trialEvidence = $this->reporter->sampledPhpCheck(
                $contract,
                $method,
                [$trial],
                receiverMethod: $receiverMethod,
            );

            if ($trialEvidence->status !== VerificationOutcomeStatus::Refuted) {
                return false;
            }

            $trialFailure = $trialEvidence->details['failure'] ?? [];

            if (! is_array($trialFailure)) {
                return false;
            }

            if ($originalKind !== null && ($trialFailure['kind'] ?? null) !== $originalKind) {
                return false;
            }

            if ($originalClause !== null && ($trialFailure['clause'] ?? null) !== $originalClause) {
                return false;
            }

            return true;
        };

        return $this->minimizer->minimize(
            $property,
            $witness,
            new MinimizationBudget(2000),
            $preserve,
        );
    }

    private function contractNeedsStructuredMinimization(MethodContract $contract, ?ContractReceiver $receiver): bool
    {
        if ($receiver !== null && ($receiver->isEnum || $receiver->hasFields())) {
            return true;
        }

        foreach ($contract->parameters as $parameter) {
            if ($parameter->type === ExpressionType::ValueObject) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function minimizeValueObjectFailure(
        MethodContract $contract,
        Closure $method,
        array $normalized,
        int $seed,
        mixed $originalKind,
        mixed $originalClause,
        ?ContractReceiver $receiver = null,
        ?Closure $receiverMethod = null,
    ): MinimizationResult {
        $registry = $this->mappings ?? new ValueObjectMappingRegistry();
        [$flatOriginal, $leafBindings] = $this->flattenAssignments($contract, $normalized, $registry, $receiver);
        $property = new PropertySpecification(
            name: 'checkContract failure for ' . $contract->target(),
            bindings: $leafBindings,
            assumption: new BooleanLiteral(true),
            conclusion: new BooleanLiteral(false),
        );
        $witness = Witness::forProperty(
            $property,
            $flatOriginal,
            new ReproducibilityMetadata(
                generator: 'pest-formal-check-contract',
                targetPlatform: PhpTargetPlatform::TARGET,
                seed: $seed,
                options: ['contract' => $contract->fingerprint()],
            ),
        );

        $preserve = function (array $trial, SemanticReplay $replay) use (
            $contract,
            $method,
            $registry,
            $originalKind,
            $originalClause,
            $receiver,
            $receiverMethod,
        ): bool {
            $sample = $this->unflattenAssignments($contract, $trial, $registry, $receiver);
            $trialEvidence = $this->reporter->sampledPhpCheck(
                $contract,
                $method,
                [$sample],
                receiverMethod: $receiverMethod,
            );

            if ($trialEvidence->status !== VerificationOutcomeStatus::Refuted) {
                return false;
            }

            $trialFailure = $trialEvidence->details['failure'] ?? [];

            if (! is_array($trialFailure)) {
                return false;
            }

            if ($originalKind !== null && ($trialFailure['kind'] ?? null) !== $originalKind) {
                return false;
            }

            if ($originalClause !== null && ($trialFailure['clause'] ?? null) !== $originalClause) {
                return false;
            }

            return true;
        };

        $minimized = $this->minimizer->minimize(
            $property,
            $witness,
            new MinimizationBudget(2000),
            $preserve,
        );

        return new MinimizationResult(
            original: $minimized->original,
            minimized: $minimized->minimized,
            originalValues: $this->unflattenAssignments($contract, $minimized->originalValues, $registry, $receiver),
            minimizedValues: $this->unflattenAssignments($contract, $minimized->minimizedValues, $registry, $receiver),
            attempts: $minimized->attempts,
            maxAttempts: $minimized->maxAttempts,
            improved: $minimized->improved,
            budgetExhausted: $minimized->budgetExhausted,
        );
    }

    /**
     * @param  array<string, mixed>  $assignments
     * @return array{array<string, int|bool|\UnitEnum>, list<VariableBinding>}
     */
    private function flattenAssignments(
        MethodContract $contract,
        array $assignments,
        ValueObjectMappingRegistry $registry,
        ?ContractReceiver $receiver = null,
    ): array {
        $flat = [];
        $bindings = [];

        if ($receiver !== null && ($receiver->isEnum || $receiver->hasFields())) {
            $receiverValue = $assignments[$receiver->sampleKey()] ?? null;

            if ($receiver->isEnum) {
                if (! $receiverValue instanceof \UnitEnum) {
                    throw new \InvalidArgumentException('Sample receiver $this is not an enum case.');
                }

                $flat[$receiver->sampleKey()] = $receiverValue;
                $bindings[] = new VariableBinding(
                    $receiver->sampleKey(),
                    ExpressionType::Enum,
                    $contract->source->span,
                    $receiver->class,
                );
            } else {
                if (! $receiverValue instanceof ValueObjectValue) {
                    throw new \InvalidArgumentException('Sample receiver $this is not a mapped value-object value.');
                }

                $this->flattenValueObject($receiver->sampleKey(), $receiverValue, $flat, $bindings);
            }
        }

        foreach ($contract->parameters as $parameter) {
            $value = $assignments[$parameter->name] ?? null;

            if ($parameter->type === ExpressionType::ValueObject) {
                if (! $value instanceof ValueObjectValue) {
                    throw new \InvalidArgumentException("Sample parameter \${$parameter->name} is not a mapped value-object value.");
                }

                $this->flattenValueObject($parameter->name, $value, $flat, $bindings);

                continue;
            }

            $flat[$parameter->name] = $value;
            $bindings[] = new VariableBinding(
                $parameter->name,
                $parameter->type,
                $parameter->span,
                $parameter->enumClass,
            );
        }

        return [$flat, $bindings];
    }

    /**
     * @param  array<string, int|bool|\UnitEnum>  $flat
     * @param  list<VariableBinding>  $bindings
     */
    private function flattenValueObject(string $prefix, ValueObjectValue $value, array &$flat, array &$bindings): void
    {
        foreach ($value->mapping->fields as $field) {
            $path = $prefix . '.' . $field->name;
            $item = $value->fields[$field->name] ?? null;

            if ($field->type->kind === MappedTypeKind::ValueObject) {
                if (! $item instanceof ValueObjectValue) {
                    throw new \InvalidArgumentException("Mapped nested field {$path} is not a mapped value-object value.");
                }

                $this->flattenValueObject($path, $item, $flat, $bindings);

                continue;
            }

            if (! is_int($item) && ! is_bool($item) && ! $item instanceof \UnitEnum) {
                throw new \InvalidArgumentException("Mapped field {$path} has an unsupported value.");
            }

            $flat[$path] = $item;
            $bindings[] = new VariableBinding(
                $path,
                $this->expressionTypeFor($field->type->kind, $path),
                null,
                $field->type->kind === MappedTypeKind::Enum ? $field->type->className : null,
            );
        }
    }

    private function expressionTypeFor(MappedTypeKind $kind, string $path): ExpressionType
    {
        return match ($kind) {
            MappedTypeKind::Integer => ExpressionType::Integer,
            MappedTypeKind::Boolean => ExpressionType::Boolean,
            MappedTypeKind::Enum => ExpressionType::Enum,
            MappedTypeKind::ValueObject => throw new \InvalidArgumentException("Mapped nested field {$path} is not a scalar or enum leaf."),
        };
    }

    /**
     * @param  array<string, int|bool|\UnitEnum>  $flat
     * @return array<string, mixed>
     */
    private function unflattenAssignments(
        MethodContract $contract,
        array $flat,
        ValueObjectMappingRegistry $registry,
        ?ContractReceiver $receiver = null,
    ): array {
        $sample = [];

        if ($receiver !== null && ($receiver->isEnum || $receiver->hasFields())) {
            $sample[$receiver->sampleKey()] = $receiver->isEnum
                ? ($flat[$receiver->sampleKey()] ?? null)
                : $this->unflattenValueObject($receiver->class, $receiver->sampleKey(), $flat, $registry);
        }

        foreach ($contract->parameters as $parameter) {
            if ($parameter->type === ExpressionType::ValueObject) {
                $sample[$parameter->name] = $this->unflattenValueObject(
                    (string) $parameter->valueObjectClass,
                    $parameter->name,
                    $flat,
                    $registry,
                );

                continue;
            }

            $sample[$parameter->name] = $flat[$parameter->name] ?? null;
        }

        return $sample;
    }

    /**
     * @param  array<string, int|bool|\UnitEnum>  $flat
     * @return array<string, mixed>
     */
    private function unflattenValueObject(
        string $class,
        string $prefix,
        array $flat,
        ValueObjectMappingRegistry $registry,
    ): array {
        $mapping = ContractValueObjects::mappingFor($class, $registry);

        if ($mapping === null) {
            throw new \InvalidArgumentException("No value-object mapping is registered for {$class}.");
        }

        $fields = [];

        foreach ($mapping->fields as $field) {
            $path = $prefix . '.' . $field->name;

            if ($field->type->kind === MappedTypeKind::ValueObject) {
                $fields[$field->name] = $this->unflattenValueObject((string) $field->type->className, $path, $flat, $registry);

                continue;
            }

            $fields[$field->name] = $flat[$path] ?? null;
        }

        return $fields;
    }

    /**
     * @param  list<string>  $extraAssumptions
     */
    private function minimizedEvidence(
        MethodContract $contract,
        Closure $method,
        ContractEvidence $originalEvidence,
        MinimizationResult $minimization,
        array $extraAssumptions,
        int $seed,
        int $inputCount,
        ?Closure $receiverMethod = null,
    ): ContractEvidence {
        $finalEvidence = $this->reporter->sampledPhpCheck(
            $contract,
            $method,
            [$minimization->minimizedValues],
            $extraAssumptions,
            null,
            $seed,
            $inputCount,
            $receiverMethod,
        );

        if ($finalEvidence->status !== VerificationOutcomeStatus::Refuted) {
            return $originalEvidence;
        }

        $details = $finalEvidence->details;
        $originalDetails = $originalEvidence->details;
        $failure = $details['failure'] ?? [];
        $originalFailure = $originalDetails['failure'] ?? null;

        $details['checkedSamples'] = $originalDetails['checkedSamples'] ?? 1;
        $details['passedSamples'] = $originalDetails['passedSamples'] ?? 0;
        $details['failedSamples'] = $originalDetails['failedSamples'] ?? 1;
        $details['skippedSamples'] = $originalDetails['skippedSamples'] ?? 0;
        $details['discardedSamples'] = $originalDetails['discardedSamples'] ?? 0;
        $details['inputCount'] = $inputCount;
        $details['seed'] = $seed;

        if (isset($originalDetails['discarded'])) {
            $details['discarded'] = $originalDetails['discarded'];
        }

        $details['minimization'] = [
            'description' => $minimization->describe(),
            'improved' => $minimization->improved,
            'attempts' => $minimization->attempts,
            'maxAttempts' => $minimization->maxAttempts,
            'budgetExhausted' => $minimization->budgetExhausted,
            'original' => is_array($originalFailure) ? ($originalFailure['assignments'] ?? []) : [],
            'minimized' => is_array($failure) ? ($failure['assignments'] ?? []) : [],
        ];

        if (is_array($originalFailure)) {
            $details['originalFailure'] = $originalFailure;
        }

        return new ContractEvidence(
            kind: $finalEvidence->kind,
            status: VerificationOutcomeStatus::Refuted,
            contract: $contract,
            assumptions: $finalEvidence->assumptions,
            summary: sprintf(
                'Sampled PHP check refuted the contract for %s after shrinking the smallest failing input found (seed=%d inputs=%d checked=%d passed=%d failed=%d skipped=%d discarded=%d): [%s] %s. This is a test with sampled evidence, not a proof.',
                $contract->target(),
                $seed,
                $inputCount,
                is_int($details['checkedSamples']) ? $details['checkedSamples'] : 1,
                is_int($details['passedSamples']) ? $details['passedSamples'] : 0,
                is_int($details['failedSamples']) ? $details['failedSamples'] : 1,
                is_int($details['skippedSamples']) ? $details['skippedSamples'] : 0,
                is_int($details['discardedSamples']) ? $details['discardedSamples'] : 0,
                is_array($failure) ? (string) ($failure['kind'] ?? 'failure') : 'failure',
                is_array($failure) ? ContractFailureDescription::summary($failure) : 'failure',
            ),
            failureLocation: $finalEvidence->failureLocation,
            experimental: false,
            details: $details,
        );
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
}
