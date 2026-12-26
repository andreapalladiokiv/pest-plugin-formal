<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\SourceSpan;

/**
 * Declared return type and source location of a method contract. The result
 * itself is named in Ensures by calling the method with its own parameters.
 *
 * @api
 */
final readonly class ContractResult
{
    public function __construct(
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
        return sprintf('%s (%s)', $this->describeType(), $this->span->format());
    }
}
