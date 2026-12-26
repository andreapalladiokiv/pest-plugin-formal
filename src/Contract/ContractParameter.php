<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\SourceSpan;

/**
 * @api
 */
final readonly class ContractParameter
{
    public function __construct(
        public string $name,
        public ExpressionType $type,
        public SourceSpan $span,
        public ?string $enumClass = null,
        public ?string $valueObjectClass = null,
    ) {}

    public function describeType(): string
    {
        if ($this->type === ExpressionType::Enum) {
            return 'enum ' . (string) $this->enumClass;
        }

        if ($this->type === ExpressionType::ValueObject) {
            return 'value object ' . (string) $this->valueObjectClass;
        }

        return $this->type->value;
    }

    public function describe(): string
    {
        return sprintf('$%s: %s (%s)', $this->name, $this->describeType(), $this->span->format());
    }
}
