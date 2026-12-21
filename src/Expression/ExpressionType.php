<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

enum ExpressionType: string
{
    case Integer = 'integer';
    case Boolean = 'boolean';
    case Enum = 'enum';
}
