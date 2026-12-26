<?php

declare(strict_types=1);

namespace Pest\Formal\Domain\Contract;

use Pest\Formal\Domain\MappedType;
use Pest\Formal\Domain\MappedTypeKind;

/**
 * @api
 */
final readonly class ResolvedType
{
    private function __construct(
        public ResolvedTypeKind $kind,
        public ?string $className = null,
    ) {}

    public static function integer(): self
    {
        return new self(ResolvedTypeKind::Integer);
    }

    public static function boolean(): self
    {
        return new self(ResolvedTypeKind::Boolean);
    }

    public static function enum(string $enumClass): self
    {
        return new self(ResolvedTypeKind::Enum, ltrim($enumClass, '\\'));
    }

    public static function valueObject(string $class): self
    {
        return new self(ResolvedTypeKind::ValueObject, ltrim($class, '\\'));
    }

    public static function fromMappedType(MappedType $type): self
    {
        return match ($type->kind) {
            MappedTypeKind::Integer => self::integer(),
            MappedTypeKind::Boolean => self::boolean(),
            MappedTypeKind::Enum => self::enum((string) $type->className),
            MappedTypeKind::ValueObject => self::valueObject((string) $type->className),
        };
    }

    public function describe(): string
    {
        return match ($this->kind) {
            ResolvedTypeKind::Integer => 'integer',
            ResolvedTypeKind::Boolean => 'boolean',
            ResolvedTypeKind::Enum => 'enum ' . $this->className,
            ResolvedTypeKind::ValueObject => 'value object ' . $this->className,
        };
    }

    public function equals(self $other): bool
    {
        if ($this->kind !== $other->kind) {
            return false;
        }

        if ($this->className === null || $other->className === null) {
            return $this->className === $other->className;
        }

        return strcasecmp($this->className, $other->className) === 0;
    }
}
