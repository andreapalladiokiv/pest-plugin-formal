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
     * @param  array<string, mixed>|null  $satisfyingAssignment  Optional
     *         user-supplied assignment that is rechecked against the
     *         assumptions by DeclaredSemantics. It is never trusted blindly and
     *         is not part of the property identity/fingerprint.
     */
    public function __construct(
        public string $name,
        public array $bindings,
        public Expression $assumption,
        public Expression $conclusion,
        public ?array $satisfyingAssignment = null,
    ) {}

    public function environment(): VariableEnvironment
    {
        return new VariableEnvironment($this->bindings);
    }

    /**
     * Supplies a concrete candidate assignment for the assumptions. The
     * assignment is rechecked by DeclaredSemantics during verification; an
     * invalid or non-satisfying assignment never establishes satisfiability.
     *
     * @param  array<string, mixed>  $assignments
     */
    public function satisfiedBy(array $assignments): self
    {
        return new self(
            $this->name,
            $this->bindings,
            $this->assumption,
            $this->conclusion,
            $assignments,
        );
    }
}
