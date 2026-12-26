<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use RuntimeException;

/**
 * Failure while evaluating an extra method call in a sampled condition
 * (exception, invalid result type or argument conversion error).
 *
 * @internal
 */
final class ContractMethodCallFailed extends RuntimeException
{
    public function __construct(
        public readonly string $failureKind,
        string $message,
    ) {
        parent::__construct($message);
    }
}
