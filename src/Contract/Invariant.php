<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Attribute;

/**
 * Declares a class invariant: a condition that every object of the class must
 * satisfy. The attribute goes on a class and can be repeated; invariants of
 * parent classes and used traits apply too. Conditions may read `$this->field`
 * (including private fields) and `self::CONSTANT`, but may not call methods or
 * refer to parameters.
 *
 * Invariant attributes check nothing in a running application; a constructor
 * still keeps its own runtime checks. `checkContract()` uses the invariant to
 * guide generated objects and, for constructors, to check that satisfying
 * values are accepted and violating values are refused.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class Invariant
{
    public function __construct(public string $condition) {}
}
