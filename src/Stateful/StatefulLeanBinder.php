<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class StatefulLeanBinder
{
    public function __construct(
        public string $name,
        public string $type,
        public ?string $assumption = null,
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_\']*$/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid Lean binder name: {$name}");
        }

        if (trim($type) === '') {
            throw new InvalidArgumentException("Lean binder {$name} requires a type.");
        }
    }
}
