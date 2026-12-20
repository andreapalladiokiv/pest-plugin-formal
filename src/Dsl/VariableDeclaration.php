<?php

declare(strict_types=1);

namespace Pest\Formal\Dsl;

use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;

final readonly class VariableDeclaration
{
    public function __construct(public ExpressionType $type) {}

    public static function integer(): self
    {
        return new self(ExpressionType::Integer);
    }

    public static function boolean(): self
    {
        return new self(ExpressionType::Boolean);
    }

    public function bind(string $name): VariableBinding
    {
        return new VariableBinding($name, $this->type);
    }
}
