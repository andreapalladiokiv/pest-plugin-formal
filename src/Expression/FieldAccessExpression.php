<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;
use Pest\Formal\Domain\FiniteEnum;

/**
 * Reads one explicitly mapped field of a value-object expression, such as
 * `$left->currency` or `$this->subtract($left, $right)->minorUnits`. Field access is
 * structural over the mapping, never PHP object identity.
 *
 * @api
 */
final readonly class FieldAccessExpression implements Expression
{
    public ?string $enumClass;

    public ?string $valueObjectClass;

    public function __construct(
        public Expression $object,
        public string $fieldName,
        public ExpressionType $type,
        ?string $enumClass = null,
        ?string $valueObjectClass = null,
        public ?SourceSpan $span = null,
        public ?string $runtimeFieldName = null,
    ) {
        if (trim($fieldName) === '') {
            throw new InvalidArgumentException('Field access name must not be empty.');
        }

        if ($type === ExpressionType::Enum && ($enumClass === null || trim($enumClass) === '')) {
            throw new InvalidArgumentException("Field access ->{$fieldName} requires an enum class for an enum field.");
        }

        if ($type === ExpressionType::ValueObject && ($valueObjectClass === null || trim($valueObjectClass) === '')) {
            throw new InvalidArgumentException("Field access ->{$fieldName} requires a value-object class for a nested value-object field.");
        }

        if ($type === ExpressionType::Enum && $valueObjectClass !== null) {
            throw new InvalidArgumentException("Field access ->{$fieldName} may only carry an enum class for an enum field.");
        }

        if ($type === ExpressionType::ValueObject && $enumClass !== null) {
            throw new InvalidArgumentException("Field access ->{$fieldName} may only carry a value-object class for a value-object field.");
        }

        if ($type !== ExpressionType::Enum && $enumClass !== null) {
            throw new InvalidArgumentException("Field access ->{$fieldName} may only carry an enum class for an enum field.");
        }

        if ($type !== ExpressionType::ValueObject && $valueObjectClass !== null) {
            throw new InvalidArgumentException("Field access ->{$fieldName} may only carry a value-object class for a value-object field.");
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
