<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Domain\MappedTypeKind;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Expression\ExpressionType;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * Shared resolution of class constants, enum cases and readable object fields
 * for contract conditions. Symbolic parsing (attributes and Pest closures),
 * domain contract validation/PHPStan and runtime sampled checks all use the
 * same rules so diagnostics and accepted syntax cannot drift.
 *
 * @internal
 */
final class ContractMemberResolver
{
    public static function resolveConstant(string $class, string $constantName, bool $staticSyntax = false): ContractConstantResult
    {
        $class = ltrim(trim($class), '\\');

        if ($class === '' || (! class_exists($class) && ! enum_exists($class))) {
            return ContractConstantResult::error(
                'unknown_class',
                "Unknown class {$class} for constant reference {$class}::{$constantName}.",
            );
        }

        $reflection = new ReflectionClass($class);
        $class = $reflection->getName();
        $isEnum = enum_exists($class);

        if ($constantName === 'class') {
            return ContractConstantResult::error(
                'unsupported_constant',
                "ClassName::class is not a finite enum case or supported constant expression ({$class}::class).",
            );
        }

        if (! $reflection->hasConstant($constantName)) {
            if ($isEnum) {
                $enum = FiniteEnum::fromClass($class);

                return ContractConstantResult::error(
                    'stale_enum_case',
                    "Unknown enum case {$enum->class}::{$constantName}; declared cases: " . implode(', ', $enum->caseNames()) . '.',
                );
            }

            return ContractConstantResult::error(
                'unknown_constant',
                "Unknown class constant {$class}::{$constantName}; declared constants: "
                . self::constantList($reflection) . '.',
            );
        }

        $constantReflection = $reflection->getReflectionConstant($constantName);

        if (! $constantReflection instanceof ReflectionClassConstant) {
            return ContractConstantResult::error(
                'unknown_constant',
                "Unknown class constant {$class}::{$constantName}.",
            );
        }

        if ($staticSyntax && ! $isEnum && ! $reflection->isFinal() && ! $constantReflection->isFinal()) {
            return ContractConstantResult::error(
                'static_constant_not_final',
                "static::{$constantName} cannot be used in a contract on {$class}: the class and the constant are not final, so a subclass may change it; use self::{$constantName} or mark the class or constant final.",
            );
        }

        if ($isEnum) {
            $enum = FiniteEnum::fromClass($class);

            if ($enum->hasCase($constantName)) {
                return ContractConstantResult::enumCase($enum->class, $constantName);
            }
        }

        $value = $reflection->getConstant($constantName);

        if ($value instanceof \UnitEnum) {
            return ContractConstantResult::enumCase($value::class, $value->name);
        }

        if (is_int($value)) {
            return ContractConstantResult::integer($value);
        }

        if (is_bool($value)) {
            return ContractConstantResult::boolean($value);
        }

        return ContractConstantResult::error(
            'unsupported_constant_type',
            "Unsupported class constant {$class}::{$constantName} of type " . get_debug_type($value)
            . '; contract constants must be int, bool or an enum case.',
        );
    }

    /**
     * Resolves a field read on an object type. Explicit ValueObjectMapping
     * fields are preferred when registered; otherwise PHP reflection resolves
     * a declared instance property, including private properties.
     */
    public static function resolveField(
        string $class,
        string $fieldName,
        ?ValueObjectMappingRegistry $mappings,
        bool $requireReadonly = false,
        bool $isReceiver = false,
        bool $clauseIsEnsures = false,
    ): ContractFieldResult {
        $class = ltrim(trim($class), '\\');

        if ($class === '' || (! class_exists($class) && ! enum_exists($class))) {
            return ContractFieldResult::error(
                'unknown_type',
                "Unknown object type {$class} for field access ->{$fieldName}.",
            );
        }

        $reflection = new ReflectionClass($class);
        $class = $reflection->getName();

        if (enum_exists($class)) {
            return ContractFieldResult::error(
                'invalid_field_access',
                "Field access ->{$fieldName} is not supported on enum {$class}: an enum case has no instance fields.",
            );
        }

        $mapping = $mappings?->mapping($class);

        if ($mapping !== null && $mapping->hasField($fieldName)) {
            $field = $mapping->field($fieldName);
            $readonly = true;

            $mappedProperty = self::findProperty($reflection, $field->property);

            if ($mappedProperty !== null) {
                $readonly = $mappedProperty->isReadOnly();
            } else {
                $readonly = false;
            }

            if ($requireReadonly && ! $readonly) {
                return self::nonReadonlyError($class, $fieldName);
            }

            [$type, $enumClass, $valueObjectClass] = self::expressionTypeForMapped($field->type->kind, $field->type->className);

            return ContractFieldResult::ok($type, $enumClass, $valueObjectClass, $readonly, $field->name);
        }

        if ($mapping !== null) {
            foreach ($mapping->fields as $mappedField) {
                if ($mappedField->property !== $fieldName) {
                    continue;
                }

                $property = self::findProperty($reflection, $mappedField->property);
                $readonly = $property?->isReadOnly() ?? false;

                if ($requireReadonly && ! $readonly) {
                    return self::nonReadonlyError($class, $fieldName);
                }

                [$type, $enumClass, $valueObjectClass] = self::expressionTypeForMapped($mappedField->type->kind, $mappedField->type->className);

                return ContractFieldResult::ok($type, $enumClass, $valueObjectClass, $readonly, $mappedField->name);
            }
        }

        $property = self::findProperty($reflection, $fieldName);

        if ($property === null) {
            if ($mapping !== null) {
                return ContractFieldResult::error(
                    'unknown_field',
                    "Unknown field {$fieldName} on value object {$mapping->class}; mapped fields: "
                    . implode(', ', $mapping->fieldNames()) . '.',
                );
            }

            $propertyList = self::propertyList($reflection);

            return ContractFieldResult::error(
                'unknown_field',
                "Unknown field {$fieldName} on {$class}; declared properties: "
                . ($propertyList === [] ? '(none)' : implode(', ', $propertyList)) . '.',
            );
        }

        if ($property->isStatic()) {
            return ContractFieldResult::error(
                'unsupported_field_access',
                "Static property {$class}::\${$fieldName} cannot be read as an instance field in a contract condition.",
            );
        }

        $resolved = self::resolveProperty($property, $class);

        if ($resolved instanceof ContractFieldResult) {
            return $resolved;
        }

        $readonly = $property->isReadOnly();

        if ($requireReadonly && ! $readonly) {
            return self::nonReadonlyError($class, $fieldName);
        }

        return ContractFieldResult::ok($resolved[0], $resolved[1], $resolved[2], $readonly, $fieldName);
    }

    /**
     * @return list<string>
     */
    public static function propertyNames(string $class): array
    {
        if (! class_exists($class) || enum_exists($class)) {
            return [];
        }

        return self::propertyList(new ReflectionClass($class));
    }

    public static function propertyIsReadonly(string $class, string $property): ?bool
    {
        if (! class_exists($class) || enum_exists($class)) {
            return null;
        }

        $reflection = new ReflectionClass($class);
        $resolved = self::findProperty($reflection, $property);

        return $resolved?->isReadOnly();
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     */
    private static function findProperty(ReflectionClass $reflection, string $name): ?ReflectionProperty
    {
        if ($reflection->hasProperty($name)) {
            return $reflection->getProperty($name);
        }

        for ($parent = $reflection->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
            if ($parent->hasProperty($name)) {
                return $parent->getProperty($name);
            }
        }

        return null;
    }

    private static function nonReadonlyError(string $class, string $fieldName): ContractFieldResult
    {
        return ContractFieldResult::error(
            'non_readonly_field',
            "Non-readonly field \$this->{$fieldName} on {$class} cannot be read in Ensures: the value before and after the call is ambiguous until Remember() (Later) names the value before the call; make the field readonly or read it only in Requires.",
        );
    }

    /**
     * @return array{ExpressionType, ?string, ?string}|ContractFieldResult
     */
    private static function resolveProperty(ReflectionProperty $property, string $class): array|ContractFieldResult
    {
        $type = $property->getType();

        if (! $type instanceof ReflectionNamedType || $type->allowsNull()) {
            return ContractFieldResult::error(
                'unsupported_field_type',
                "Field {$class}::\${$property->getName()} must have a non-nullable int, bool, enum or mapped value-object type to be read in a contract.",
            );
        }

        $name = $type->getName();

        if ($name === 'int') {
            return [ExpressionType::Integer, null, null];
        }

        if ($name === 'bool') {
            return [ExpressionType::Boolean, null, null];
        }

        if ($name === 'self' || $name === 'static') {
            $name = $property->getDeclaringClass()->getName();
        }

        if (enum_exists($name)) {
            return [ExpressionType::Enum, FiniteEnum::fromClass($name)->class, null];
        }

        if (class_exists($name)) {
            return [ExpressionType::ValueObject, null, $name];
        }

        return ContractFieldResult::error(
            'unsupported_field_type',
            "Field {$class}::\${$property->getName()} has unsupported type {$name}; contract fields must be int, bool, enum or mapped value object.",
        );
    }

    /**
     * @return array{ExpressionType, ?string, ?string}
     */
    private static function expressionTypeForMapped(MappedTypeKind $kind, ?string $className): array
    {
        return match ($kind) {
            MappedTypeKind::Integer => [ExpressionType::Integer, null, null],
            MappedTypeKind::Boolean => [ExpressionType::Boolean, null, null],
            MappedTypeKind::Enum => [ExpressionType::Enum, $className, null],
            MappedTypeKind::ValueObject => [ExpressionType::ValueObject, null, $className],
        };
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     */
    private static function constantList(ReflectionClass $reflection): string
    {
        $names = [];

        foreach ($reflection->getReflectionConstants() as $constant) {
            if ($constant->isEnumCase()) {
                continue;
            }

            $names[] = $constant->getName();
        }

        return $names === [] ? '(none)' : implode(', ', $names);
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     * @return list<string>
     */
    private static function propertyList(ReflectionClass $reflection): array
    {
        $names = [];

        foreach ($reflection->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $names[] = $property->getName();
        }

        return $names;
    }
}
