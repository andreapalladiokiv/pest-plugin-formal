<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

/**
 * @api
 */
enum ExpressionType: string
{
    case Integer = 'integer';
    case Boolean = 'boolean';
    case Enum = 'enum';
    case ValueObject = 'value_object';
}
