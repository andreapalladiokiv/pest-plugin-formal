<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use InvalidArgumentException;

/**
 * @api
 */
enum MappedTypeKind: string
{
    case Integer = 'integer';
    case Boolean = 'boolean';
    case Enum = 'enum';
    case ValueObject = 'value_object';
}

/**
 * Explicit domain type used in value-object field mappings. Only these types
 * cross the mapping boundary; there is no implicit scalar conversion.
  * @api
  */
final readonly class MappedType
{
    private function __construct(
        public MappedTypeKind $kind,
        public ?string $className = null,
    ) {
        if ($this->kind === MappedTypeKind::Enum) {
            FiniteEnum::fromClass((string) $className);
        }

        if ($this->kind === MappedTypeKind::ValueObject) {
            $class = ltrim((string) $className, '\\');

            if ($class === '' || ! class_exists($class)) {
                throw new InvalidArgumentException("Mapped value-object class not found: {$className}");
            }
        }
    }

    public static function integer(): self
    {
        return new self(MappedTypeKind::Integer);
    }

    public static function boolean(): self
    {
        return new self(MappedTypeKind::Boolean);
    }

    public static function enum(string $enumClass): self
    {
        return new self(MappedTypeKind::Enum, FiniteEnum::fromClass($enumClass)->class);
    }

    public static function valueObject(string $class): self
    {
        return new self(MappedTypeKind::ValueObject, ltrim($class, '\\'));
    }

    public function describe(): string
    {
        return match ($this->kind) {
            MappedTypeKind::Integer => 'int',
            MappedTypeKind::Boolean => 'bool',
            MappedTypeKind::Enum => 'enum ' . $this->className,
            MappedTypeKind::ValueObject => 'value object ' . $this->className,
        };
    }

    public function equals(self $other): bool
    {
        return $this->kind === $other->kind && $this->className === $other->className;
    }
}
