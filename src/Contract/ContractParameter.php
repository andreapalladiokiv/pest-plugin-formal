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
    ) {}

    public function describeType(): string
    {
        return $this->type === ExpressionType::Enum
            ? 'enum ' . (string) $this->enumClass
            : $this->type->value;
    }

    public function describe(): string
    {
        return sprintf('$%s: %s (%s)', $this->name, $this->describeType(), $this->span->format());
    }
}
