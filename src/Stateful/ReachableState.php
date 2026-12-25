<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

/**
 * @api
 */
final readonly class ReachableState
{
    public function __construct(
        public mixed $state,
        public ExploredTrace $trace,
    ) {}
}
