<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;

final readonly class VariableBinding
{
    public function __construct(
        public string $name,
        public ExpressionType $type,
        public ?SourceSpan $span = null,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Variable binding name must not be empty.');
        }
    }
}
