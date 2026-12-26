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

    public function __construct(
        public string $name,
        public ExpressionType $type,
        public ?SourceSpan $span = null,
        ?string $enumClass = null,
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

        if ($type === ExpressionType::Enum && enum_exists($enumClass)) {
            $enumClass = FiniteEnum::fromClass($enumClass)->class;
        }

        $this->enumClass = $enumClass;
    }

    public function describeType(): string
    {
        return $this->type === ExpressionType::Enum
            ? 'enum ' . $this->enumClass
            : $this->type->value;
    }
}
