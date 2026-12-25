<?php

declare(strict_types=1);

namespace Pest\Formal\Dsl;

use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;

/**
 * @api
 */
final readonly class VariableDeclaration
{
    public function __construct(
        public ExpressionType $type,
        public ?string $enumClass = null,
    ) {}

    public static function integer(): self
    {
        return new self(ExpressionType::Integer);
    }

    public static function boolean(): self
    {
        return new self(ExpressionType::Boolean);
    }

    /**
     * Declares an element of a finite PHP enum. Every case becomes a distinct
     * Lean constructor, so strict case identity is preserved.
     */
    public static function finiteEnum(string $enumClass): self
    {
        $enum = FiniteEnum::fromClass($enumClass);

        return new self(ExpressionType::Enum, $enum->class);
    }

    public function bind(string $name): VariableBinding
    {
        return new VariableBinding($name, $this->type, null, $this->enumClass);
    }
}
