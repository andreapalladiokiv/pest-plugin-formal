<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class VariableReference implements Expression
{
    public function __construct(
        public string $name,
        public ExpressionType $type,
        public ?SourceSpan $span = null,
        public ?string $enumClass = null,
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
