<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Attribute;

/**
 * Declares a postcondition for a method contract from PHP source. Calling the
 * contract method itself with its own parameters in order denotes the method
 * return value, for example `$this->sub($a, $b) === $a - $b` (or
 * `self::sub($a, $b)` for a static method).
 *
 * @api
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class Ensures
{
    public function __construct(public string $condition) {}
}
