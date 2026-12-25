<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Attribute;

/**
 * Declares a postcondition for a method contract from PHP source. The reserved
 * reference `$result` denotes the method return value.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class Ensures
{
    public function __construct(public string $condition) {}
}
