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

        return $this->checkContract(
            $contract,
            $this->methodCallable($class, $method),
            $seed,
            $extraInputs,
        );
    }

    /**
     * @param  Closure(mixed...): mixed  $method
     * @param  array<array-key, mixed>  $extraInputs
     */
    public function checkContract(
        MethodContract $contract,
        Closure $method,
        int $seed = ContractInputGenerator::DEFAULT_SEED,
        array $extraInputs = [],
    ): ContractCheckResult {
        if ($contract->ensures === []) {
            throw new ContractCheckRefused(sprintf(
                'Contract check for %s refused: the contract has no Ensures clause, so there is nothing to check.',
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

        $inputCount = count($samples);
        $extraAssumptions = [
            'checkContract(): deterministic generated inputs (seed ' . $seed . ')',
            'sampled PHP test evidence only; not a proof',
        ];

        $evidence = $this->reporter->sampledPhpCheck(
            $contract,
            $method,
            $samples,
            $extraAssumptions,
            null,
            $seed,
            $inputCount,
        );
        $minimization = null;

        if ($evidence->status === VerificationOutcomeStatus::Refuted) {
            $minimization = $this->minimizeFailure($contract, $method, $evidence, $seed);
            $evidence = $this->minimizedEvidence(
                $contract,
                $method,
                $evidence,
                $minimization,
                $extraAssumptions,
                $seed,
                $inputCount,
            );
        }

        return new ContractCheckResult(
            contract: $contract,
            evidence: $evidence,
            seed: $seed,
            generatedInputs: count($generated),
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
    ): MinimizationResult {
        $failure = $evidence->details['failure'] ?? [];
        $rawAssignments = is_array($failure) && is_array($failure['assignments'] ?? null)
            ? $failure['assignments']
            : [];
        $normalized = ContractSampleNormalizer::normalize($contract, $rawAssignments, $this->mappings);
        $originalKind = is_array($failure) ? ($failure['kind'] ?? null) : null;
        $originalClause = is_array($failure) ? ($failure['clause'] ?? null) : null;

        if ($this->contractHasValueObjectParameters($contract)) {
            return $this->minimizeValueObjectFailure($contract, $method, $normalized, $seed, $originalKind, $originalClause);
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
        ): bool {
            $trialEvidence = $this->reporter->sampledPhpCheck($contract, $method, [$trial]);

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

    private function contractHasValueObjectParameters(MethodContract $contract): bool
    {
        foreach ($contract->parameters as $parameter) {
            if ($parameter->type === ExpressionType::ValueObject) {
                return true;
            }
        }

        return false;
    }

    private function valueObjectRegistry(): ValueObjectMappingRegistry
    {
        if ($this->mappings === null) {
            throw new InvalidArgumentException(
                'checkContract() with mapped value-object parameters requires a ValueObjectMappingRegistry.',
            );
        }

        return $this->mappings;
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
    ): MinimizationResult {
        $registry = $this->valueObjectRegistry();
        [$flatOriginal, $leafBindings] = $this->flattenAssignments($contract, $normalized, $registry);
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
        ): bool {
            $sample = $this->unflattenAssignments($contract, $trial, $registry);
            $trialEvidence = $this->reporter->sampledPhpCheck($contract, $method, [$sample]);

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
            originalValues: $this->unflattenAssignments($contract, $minimized->originalValues, $registry),
            minimizedValues: $this->unflattenAssignments($contract, $minimized->minimizedValues, $registry),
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
    ): array {
        $flat = [];
        $bindings = [];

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
    ): array {
        $sample = [];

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
        $mapping = $registry->mapping($class);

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
    ): ContractEvidence {
        $finalEvidence = $this->reporter->sampledPhpCheck(
            $contract,
            $method,
            [$minimization->minimizedValues],
            $extraAssumptions,
            null,
            $seed,
            $inputCount,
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
