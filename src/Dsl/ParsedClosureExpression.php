<?php

declare(strict_types=1);

namespace Pest\Formal\Dsl;

use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\VariableBinding;

/**
 * @api
 */
final readonly class ParsedClosureExpression
{
    /**
     * @param  list<VariableBinding>  $bindings
     */
    public function __construct(
        public Expression $expression,
        public array $bindings,
    ) {}
}
