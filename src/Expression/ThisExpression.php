<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;
use Pest\Formal\Domain\FiniteEnum;

/**
 * Reference to the receiver object of the method whose contract is being
 * evaluated (`$this` in attributes, or the declared receiver parameter in a
 * contract() closure). In an enum method it denotes the enum case; in a class
 * method it denotes the object the method was called on.
 *
 * @api
 */
final readonly class ThisExpression implements Expression
{
    public const string ASSIGNMENT_KEY = '$this';

    public ?string $enumClass;

    public ?string $valueObjectClass;

    public function __construct(
        public ExpressionType $type,
        ?string $enumClass = null,
        ?string $valueObjectClass = null,
        public ?SourceSpan $span = null,
    ) {
        if ($type === ExpressionType::Enum) {
            if ($enumClass === null || trim($enumClass) === '') {
                throw new InvalidArgumentException('$this requires an enum class for an enum receiver.');
            }

            if ($valueObjectClass !== null) {
                throw new InvalidArgumentException('$this may only carry an enum class for an enum receiver.');
            }
        } elseif ($type === ExpressionType::ValueObject) {
            if ($valueObjectClass === null || trim($valueObjectClass) === '') {
                throw new InvalidArgumentException('$this requires a value-object class for an object receiver.');
            }

            if ($enumClass !== null) {
                throw new InvalidArgumentException('$this may only carry a value-object class for an object receiver.');
            }
        } else {
            throw new InvalidArgumentException('$this must be an enum case or an object receiver.');
        }

        if ($type === ExpressionType::Enum) {
            $this->enumClass = enum_exists($enumClass)
                ? FiniteEnum::fromClass($enumClass)->class
                : $enumClass;
            $this->valueObjectClass = null;
        } else {
            $this->enumClass = null;
            $this->valueObjectClass = ltrim(trim($valueObjectClass), '\\');
        }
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
