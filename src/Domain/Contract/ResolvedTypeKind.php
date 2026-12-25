<?php

declare(strict_types=1);

namespace Pest\Formal\Domain\Contract;

/**
 * @api
 */
enum ResolvedTypeKind: string
{
    case Integer = 'integer';
    case Boolean = 'boolean';
    case Enum = 'enum';
    case ValueObject = 'value_object';
}
