<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;
use Pest\Formal\Domain\FiniteEnum;

/**
 * @api
 */
final readonly class VariableReference implements Expression
{
    public ?string $enumClass;

    public ?string $valueObjectClass;

    public function __construct(
        public string $name,
        public ExpressionType $type,
        public ?SourceSpan $span = null,
        ?string $enumClass = null,
        ?string $valueObjectClass = null,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Variable name must not be empty.');
        }

        if ($type === ExpressionType::Enum && ($enumClass === null || trim($enumClass) === '')) {
            throw new InvalidArgumentException("Enum variable reference {$name} requires an enum class.");
        }

        if ($type !== ExpressionType::Enum && $enumClass !== null) {
            throw new InvalidArgumentException("Variable reference {$name} may only carry an enum class for enum type.");
        }

        if ($type === ExpressionType::ValueObject && ($valueObjectClass === null || trim($valueObjectClass) === '')) {
            throw new InvalidArgumentException("Value-object variable reference {$name} requires a value-object class.");
        }

        if ($type !== ExpressionType::ValueObject && $valueObjectClass !== null) {
            throw new InvalidArgumentException("Variable reference {$name} may only carry a value-object class for value-object type.");
        }

        if ($type === ExpressionType::Enum && enum_exists($enumClass)) {
            $enumClass = FiniteEnum::fromClass($enumClass)->class;
        }

        $this->enumClass = $enumClass;
        $this->valueObjectClass = $valueObjectClass !== null ? ltrim(trim($valueObjectClass), '\\') : null;
    }

    public function type(): ExpressionType
    {
        return $this->type;
    }

    public function span(): ?SourceSpan
    {
        return $this->span;
    }
}
