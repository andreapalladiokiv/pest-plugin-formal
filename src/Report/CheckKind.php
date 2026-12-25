<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

/**
 * @api
 */
enum CheckKind: string
{
    case Theorem = 'theorem';
    case Property = 'property';
}
