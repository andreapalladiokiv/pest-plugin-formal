<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class InitialState
{
    public function __construct(
        public string $name,
        public mixed $state,
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid initial state name: {$name}");
        }
    }
}
