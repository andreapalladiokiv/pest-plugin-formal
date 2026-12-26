<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;
use Pest\Formal\Domain\FiniteEnum;

/**
 * @api
 */
final readonly class VariableBinding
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
            throw new InvalidArgumentException('Variable binding name must not be empty.');
        }

        if ($type === ExpressionType::Enum && ($enumClass === null || trim($enumClass) === '')) {
            throw new InvalidArgumentException("Enum variable binding {$name} requires an enum class.");
        }

        if ($type !== ExpressionType::Enum && $enumClass !== null) {
            throw new InvalidArgumentException("Variable binding {$name} may only carry an enum class for enum type.");
        }

        if ($type === ExpressionType::ValueObject && ($valueObjectClass === null || trim($valueObjectClass) === '')) {
            throw new InvalidArgumentException("Value-object variable binding {$name} requires a value-object class.");
        }

        if ($type !== ExpressionType::ValueObject && $valueObjectClass !== null) {
            throw new InvalidArgumentException("Variable binding {$name} may only carry a value-object class for value-object type.");
        }

        if ($type === ExpressionType::Enum && enum_exists($enumClass)) {
            $enumClass = FiniteEnum::fromClass($enumClass)->class;
        }

        $this->enumClass = $enumClass;
        $this->valueObjectClass = $valueObjectClass !== null ? ltrim(trim($valueObjectClass), '\\') : null;
    }

    public function describeType(): string
    {
        if ($this->type === ExpressionType::Enum) {
            return 'enum ' . $this->enumClass;
        }

        if ($this->type === ExpressionType::ValueObject) {
            return 'value object ' . $this->valueObjectClass;
        }

        return $this->type->value;
    }
}
