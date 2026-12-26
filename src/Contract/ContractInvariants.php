<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use InvalidArgumentException;
use Pest\Formal\Domain\DomainDefinitionException;
use Pest\Formal\Domain\MappedTypeKind;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Domain\ValueObjectValue;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\FieldAccessExpression;
use Pest\Formal\Expression\MatchArm;
use Pest\Formal\Expression\MatchExpression;
use Pest\Formal\Expression\MethodCallExpression;
use Pest\Formal\Expression\ThisExpression;
use Pest\Formal\Expression\VariableReference;
use Pest\Formal\Semantics\DeclaredSemantics;
use ReflectionClass;

/**
 * Evaluates class invariants on structural value-object models, finds nested
 * invariant violations, analyzes constructor parameter-to-field mapping and
 * rewrites invariant/constructor-Requires expressions for generation.
 *
 * @internal
 */
final class ContractInvariants
{
    private readonly ClassInvariantDiscovery $discovery;

    public function __construct(
        private readonly ?ValueObjectMappingRegistry $mappings = null,
        private readonly DeclaredSemantics $semantics = new DeclaredSemantics(),
        ?ClassInvariantDiscovery $discovery = null,
    ) {
        $this->discovery = $discovery ?? new ClassInvariantDiscovery($mappings);
    }

    /**
     * @return list<ClassInvariant>
     */
    public function forClass(string $class): array
    {
        return $this->discovery->discover($class);
    }

    public function evaluate(ClassInvariant $invariant, ValueObjectValue $value): bool
    {
        try {
            return $this->semantics->evaluate(
                $invariant->expression,
                [ThisExpression::ASSIGNMENT_KEY => $value],
            ) === true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Finds the first invariant violation on a value object or one of its
     * nested mapped value-object fields.
     *
     * @return array{invariant: ClassInvariant, path: string, problem: ?string}|null
     */
    public function firstViolation(ValueObjectValue $value, string $path = ''): ?array
    {
        $class = $value->mapping->class;
        $label = $path === '' ? $class : $path . ' (' . $class . ')';

        foreach ($this->forClass($class) as $invariant) {
            try {
                $result = $this->semantics->evaluate(
                    $invariant->expression,
                    [ThisExpression::ASSIGNMENT_KEY => $value],
                );
            } catch (InvalidArgumentException $exception) {
                return [
                    'invariant' => $invariant,
                    'path' => $label,
                    'problem' => 'could not evaluate invariant: ' . $exception->getMessage(),
                ];
            }

            if ($result !== true) {
                return [
                    'invariant' => $invariant,
                    'path' => $label,
                    'problem' => null,
                ];
            }
        }

        foreach ($value->mapping->fields as $field) {
            if ($field->type->kind !== MappedTypeKind::ValueObject) {
                continue;
            }

            $nested = $value->fields[$field->name] ?? null;
            $nestedPath = $path === '' ? $field->name : $path . '.' . $field->name;

            if ($nested instanceof ValueObjectValue) {
                $violation = $this->firstViolation($nested, $nestedPath);

                if ($violation !== null) {
                    return $violation;
                }
            }
        }

        return null;
    }

    public function treeHasInvariants(string $class): bool
    {
        $visited = [];

        return $this->treeHasInvariantsRecursive($class, $visited);
    }

    /**
     * @param  array<string, true>  $visited
     */
    private function treeHasInvariantsRecursive(string $class, array &$visited): bool
    {
        $key = strtolower($class);

        if (isset($visited[$key])) {
            return false;
        }

        $visited[$key] = true;

        if ($this->forClass($class) !== []) {
            return true;
        }

        $mapping = ContractValueObjects::mappingFor($class, $this->mappings);

        if ($mapping === null) {
            return false;
        }

        foreach ($mapping->fields as $field) {
            if ($field->type->kind === MappedTypeKind::ValueObject
                && $field->type->className !== null
                && $this->treeHasInvariantsRecursive($field->type->className, $visited)) {
                return true;
            }
        }

        return false;
    }

    public function modelForObject(object $object, ?string $class = null): ValueObjectValue
    {
        $class ??= $object::class;
        $mapping = ContractValueObjects::mappingFor($class, $this->mappings);

        if ($mapping === null) {
            throw new InvalidArgumentException("No value-object mapping is available for {$class}.");
        }

        try {
            return ValueObjectValue::fromObject(
                $object,
                $this->mappings ?? new ValueObjectMappingRegistry(),
                $mapping,
            );
        } catch (DomainDefinitionException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }
    }

    public function classCanChange(string $class): bool
    {
        if (! class_exists($class) || enum_exists($class)) {
            return false;
        }

        $reflection = new ReflectionClass($class);

        if ($reflection->isReadOnly()) {
            return false;
        }

        for ($current = $reflection; $current !== false; $current = $current->getParentClass()) {
            if ($current->isReadOnly()) {
                continue;
            }

            foreach ($current->getProperties() as $property) {
                if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $current->getName()) {
                    continue;
                }

                if (! $property->isReadOnly()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Maps constructor parameters to fields using promoted parameters or an
     * explicit ValueObjectMapping. Returns null when the mapping cannot be
     * determined for a constructor parameter referenced by a condition.
     *
     * @return array{known: bool, fieldToParameter: array<string, string>, parameterToField: array<string, string>}
     */
    public function constructorFieldMap(string $class): array
    {
        if (! class_exists($class) || enum_exists($class)) {
            return ['known' => false, 'fieldToParameter' => [], 'parameterToField' => []];
        }

        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        $parameters = [];

        if ($constructor !== null) {
            foreach ($constructor->getParameters() as $parameter) {
                if ($parameter->isVariadic() || $parameter->isPassedByReference()) {
                    continue;
                }

                $parameters[$parameter->getName()] = $parameter;
            }
        }

        $fieldToParameter = [];
        $parameterToField = [];
        $explicit = $this->mappings?->mapping($class);

        if ($explicit !== null) {
            foreach ($explicit->fields as $field) {
                $candidate = null;

                if (array_key_exists($field->property, $parameters)) {
                    $candidate = $field->property;
                } elseif (array_key_exists($field->name, $parameters)) {
                    $candidate = $field->name;
                }

                if ($candidate !== null) {
                    $fieldToParameter[$field->name] = $candidate;
                    $parameterToField[$candidate] ??= $field->name;
                }
            }
        } else {
            $synthetic = ContractValueObjects::syntheticMapping($class);

            if ($synthetic !== null) {
                foreach ($synthetic->fields as $field) {
                    $parameter = $parameters[$field->property] ?? null;

                    if ($parameter !== null && $parameter->isPromoted()) {
                        $fieldToParameter[$field->name] = $parameter->getName();
                        $parameterToField[$parameter->getName()] ??= $field->name;
                    }
                }
            }
        }

        return [
            'known' => $fieldToParameter !== [],
            'fieldToParameter' => $fieldToParameter,
            'parameterToField' => $parameterToField,
        ];
    }

    /**
     * Rewrites `$this->field` reads to constructor parameter variables. Sets
     * `$known` to false if any read cannot be related to a parameter.
     *
     * @param  array<string, string>  $fieldToParameter
     */
    public function rewriteThisFieldsToParameters(Expression $expression, array $fieldToParameter, bool &$known): Expression
    {
        if ($expression instanceof FieldAccessExpression && $expression->object instanceof ThisExpression) {
            $key = $expression->runtimeFieldName ?? $expression->fieldName;

            if (! isset($fieldToParameter[$key])) {
                $known = false;

                return $expression;
            }

            return new VariableReference(
                $fieldToParameter[$key],
                $expression->type,
                $expression->span(),
                $expression->enumClass,
                $expression->valueObjectClass,
            );
        }

        if ($expression instanceof ThisExpression) {
            $known = false;

            return $expression;
        }

        if ($expression instanceof FieldAccessExpression) {
            return new FieldAccessExpression(
                object: $this->rewriteThisFieldsToParameters($expression->object, $fieldToParameter, $known),
                fieldName: $expression->fieldName,
                type: $expression->type,
                enumClass: $expression->enumClass,
                valueObjectClass: $expression->valueObjectClass,
                span: $expression->span(),
                runtimeFieldName: $expression->runtimeFieldName,
            );
        }

        if ($expression instanceof BinaryExpression) {
            return new BinaryExpression(
                $expression->operator,
                $this->rewriteThisFieldsToParameters($expression->left, $fieldToParameter, $known),
                $this->rewriteThisFieldsToParameters($expression->right, $fieldToParameter, $known),
                $expression->span(),
            );
        }

        if ($expression instanceof MatchExpression) {
            return new MatchExpression(
                $this->rewriteThisFieldsToParameters($expression->subject, $fieldToParameter, $known),
                array_map(
                    fn(MatchArm $arm): MatchArm => new MatchArm(
                        $arm->cases,
                        $this->rewriteThisFieldsToParameters($arm->result, $fieldToParameter, $known),
                        $arm->span,
                    ),
                    $expression->arms,
                ),
                $expression->span(),
            );
        }

        if ($expression instanceof MethodCallExpression) {
            return new MethodCallExpression(
                $expression->methodName,
                array_map(
                    fn(Expression $argument): Expression => $this->rewriteThisFieldsToParameters($argument, $fieldToParameter, $known),
                    $expression->arguments,
                ),
                $expression->type,
                $expression->enumClass,
                $expression->span(),
                $expression->valueObjectClass,
                $expression->static,
            );
        }

        return $expression;
    }

    /**
     * Rewrites constructor parameter variables to flattened field leaf names
     * rooted at an object path (for generated receiver/parameter constraints).
     * Sets `$known` to false when a parameter has no mapped field.
     *
     * @param  array<string, string>  $parameterToLeaf
     */
    public function rewriteParametersToLeaves(Expression $expression, array $parameterToLeaf, bool &$known): Expression
    {
        if ($expression instanceof VariableReference) {
            if (! isset($parameterToLeaf[$expression->name])) {
                $known = false;

                return $expression;
            }

            return new VariableReference(
                $parameterToLeaf[$expression->name],
                $expression->type,
                $expression->span(),
                $expression->enumClass,
                $expression->valueObjectClass,
            );
        }

        if ($expression instanceof FieldAccessExpression) {
            return new FieldAccessExpression(
                object: $this->rewriteParametersToLeaves($expression->object, $parameterToLeaf, $known),
                fieldName: $expression->fieldName,
                type: $expression->type,
                enumClass: $expression->enumClass,
                valueObjectClass: $expression->valueObjectClass,
                span: $expression->span(),
                runtimeFieldName: $expression->runtimeFieldName,
            );
        }

        if ($expression instanceof BinaryExpression) {
            return new BinaryExpression(
                $expression->operator,
                $this->rewriteParametersToLeaves($expression->left, $parameterToLeaf, $known),
                $this->rewriteParametersToLeaves($expression->right, $parameterToLeaf, $known),
                $expression->span(),
            );
        }

        if ($expression instanceof MatchExpression) {
            return new MatchExpression(
                $this->rewriteParametersToLeaves($expression->subject, $parameterToLeaf, $known),
                array_map(
                    fn(MatchArm $arm): MatchArm => new MatchArm(
                        $arm->cases,
                        $this->rewriteParametersToLeaves($arm->result, $parameterToLeaf, $known),
                        $arm->span,
                    ),
                    $expression->arms,
                ),
                $expression->span(),
            );
        }

        if ($expression instanceof MethodCallExpression) {
            return new MethodCallExpression(
                $expression->methodName,
                array_map(
                    fn(Expression $argument): Expression => $this->rewriteParametersToLeaves($argument, $parameterToLeaf, $known),
                    $expression->arguments,
                ),
                $expression->type,
                $expression->enumClass,
                $expression->span(),
                $expression->valueObjectClass,
                $expression->static,
            );
        }

        return $expression;
    }

    /**
     * Rewrites `$this` in an invariant expression to a variable rooted at an
     * object path (for flattened generation constraints).
     */
    public function rebindThis(Expression $expression, string $path, string $class): Expression
    {
        if ($expression instanceof ThisExpression) {
            return new VariableReference($path, $expression->type, $expression->span(), $expression->enumClass, $class);
        }

        if ($expression instanceof FieldAccessExpression) {
            return new FieldAccessExpression(
                object: $this->rebindThis($expression->object, $path, $class),
                fieldName: $expression->fieldName,
                type: $expression->type,
                enumClass: $expression->enumClass,
                valueObjectClass: $expression->valueObjectClass,
                span: $expression->span(),
                runtimeFieldName: $expression->runtimeFieldName,
            );
        }

        if ($expression instanceof BinaryExpression) {
            return new BinaryExpression(
                $expression->operator,
                $this->rebindThis($expression->left, $path, $class),
                $this->rebindThis($expression->right, $path, $class),
                $expression->span(),
            );
        }

        if ($expression instanceof MatchExpression) {
            return new MatchExpression(
                $this->rebindThis($expression->subject, $path, $class),
                array_map(
                    fn(MatchArm $arm): MatchArm => new MatchArm(
                        $arm->cases,
                        $this->rebindThis($arm->result, $path, $class),
                        $arm->span,
                    ),
                    $expression->arms,
                ),
                $expression->span(),
            );
        }

        return $expression;
    }
}
