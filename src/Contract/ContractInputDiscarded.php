<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Expression\SourceSpan;
use RuntimeException;

/**
 * Raised while evaluating a sampled postcondition when an extra method-call
 * argument tuple does not satisfy the contract Requires clauses. The whole
 * input sample is discarded rather than treated as a method failure.
 *
 * @internal
 */
final class ContractInputDiscarded extends RuntimeException
{
    /**
     * @param  list<int|bool|string>  $arguments
     */
    public function __construct(
        public readonly string $call,
        public readonly array $arguments,
        public readonly string $violatedRequire,
        public readonly SourceSpan $requireSpan,
    ) {
        parent::__construct(sprintf(
            'extra call %s(%s) does not satisfy Requires %s at %s; input discarded',
            $call,
            implode(', ', array_map(static fn(int|bool|string $argument): string => (string) $argument, $arguments)),
            $violatedRequire,
            $requireSpan->format(),
        ));
    }
}
