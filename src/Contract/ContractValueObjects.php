<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Domain\MappedType;
use Pest\Formal\Domain\ValueObjectField;
use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Expression\SourceSpan;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * Resolves a class to an explicit opt-in ValueObjectMapping or, when the class
 * is used as the receiver of its own contract, to a structural mapping built
 * from PHP reflection. Reflection fallback never overrides an explicit
 * mapping.
 *
 * @internal
 */
final class ContractValueObjects
{
    /** @var array<string, ValueObjectMapping> */
    private static array $synthetic = [];

    public static function mappingFor(string $class, ?ValueObjectMappingRegistry $registry): ?ValueObjectMapping
    {
        $normalized = ltrim(trim($class), '\\');

        if ($normalized === '' || ! class_exists($normalized) || enum_exists($normalized)) {
            return null;
        }

        if ($registry !== null) {
            $mapping = $registry->mapping($normalized);

            if ($mapping !== null) {
                return $mapping;
            }
        }

        return self::syntheticMapping($normalized);
    }

    public static function syntheticMapping(string $class): ?ValueObjectMapping
    {
        $normalized = ltrim(trim($class), '\\');

        if ($normalized === '' || ! class_exists($normalized) || enum_exists($normalized)) {
            return null;
        }

        $key = strtolower($normalized);

        if (isset(self::$synthetic[$key])) {
            return self::$synthetic[$key];
        }

        $reflection = new ReflectionClass($normalized);
        $realName = $reflection->getName();
        $file = $reflection->getFileName();
        $file = $file === false ? 'reflection' : $file;
        $startLine = max(1, $reflection->getStartLine());
        $endLine = max($startLine, $reflection->getEndLine());
        $classSpan = new SourceSpan($file, $startLine, 1, $endLine, 1);
        $fields = [];
        $seen = [];
        $declaringClasses = [];

        for ($current = $reflection; $current !== false; $current = $current->getParentClass()) {
            $declaringClasses[] = $current;
        }

        foreach ($declaringClasses as $declaring) {
            foreach ($declaring->getProperties() as $property) {
                if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $declaring->getName()) {
                    continue;
                }

                $name = $property->getName();

                if (isset($seen[$name])) {
                    continue;
                }

                $type = self::mappedTypeForProperty($property);

                if ($type === null) {
                    continue;
                }

                $seen[$name] = true;
                $fields[] = new ValueObjectField(
                    name: $name,
                    property: $name,
                    type: $type,
                    span: $classSpan,
                    mappingSpan: $classSpan,
                    declaredPhpType: $property->getType() instanceof ReflectionNamedType
                        ? $property->getType()->getName()
                        : 'mixed',
                    propertyClass: $property->getDeclaringClass()->getName(),
                );
            }
        }

        $mapping = ValueObjectMapping::fromValidated(
            class: $realName,
            shortName: $reflection->getShortName(),
            file: $file,
            span: $classSpan,
            fields: $fields,
        );

        return self::$synthetic[$key] = $mapping;
    }

    public static function clearCache(): void
    {
        self::$synthetic = [];
    }

    private static function mappedTypeForProperty(ReflectionProperty $property): ?MappedType
    {
        $type = $property->getType();

        if (! $type instanceof ReflectionNamedType || $type->allowsNull()) {
            return null;
        }

        $name = $type->getName();

        if ($name === 'int') {
            return MappedType::integer();
        }

        if ($name === 'bool') {
            return MappedType::boolean();
        }

        if ($name === 'self' || $name === 'static') {
            $where = $property->getDeclaringClass()->getName();

            return class_exists($where) && ! enum_exists($where)
                ? MappedType::valueObject($where)
                : null;
        }

        if (enum_exists($name)) {
            return MappedType::enum(FiniteEnum::fromClass($name)->class);
        }

        if (class_exists($name)) {
            return MappedType::valueObject($name);
        }

        return null;
    }
}
