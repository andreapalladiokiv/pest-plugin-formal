<?php

declare(strict_types=1);

namespace Pest\Formal\Dsl;

use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableEnvironment;

/**
 * @api
 */
final readonly class PropertySpecification
{
    /**
     * @param  list<VariableBinding>  $bindings
     */
    public function __construct(
        public string $name,
        public array $bindings,
        public Expression $assumption,
        public Expression $conclusion,
    ) {}

    public function environment(): VariableEnvironment
    {
        return new VariableEnvironment($this->bindings);
    }
}
