<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use InvalidArgumentException;

/**
 * Raised when checkContract() refuses a contract that cannot be checked, for
 * example because it declares no Ensures clauses.
 *
 * @api
 */
final class ContractCheckRefused extends InvalidArgumentException {}
