<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

/**
 * @api
 */
enum StatefulObligationKind: string
{
    case Base = 'base';
    case Preservation = 'preservation';
}
