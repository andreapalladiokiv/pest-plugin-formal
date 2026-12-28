<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

/**
 * @api
 */
enum ContractClauseKind: string
{
    case Requires = 'requires';
    case Ensures = 'ensures';
    case Invariant = 'invariant';
}
