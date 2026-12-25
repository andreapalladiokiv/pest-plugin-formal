<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Attribute;

/**
 * Declares a precondition for a method contract from PHP source. Attributes are
 * optional: a contract may instead be declared with Pest closures or omitted in
 * favour of the model-only property DSL.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class Requires
{
    public function __construct(public string $condition) {}
}
