<?php

declare(strict_types=1);

namespace Pest\Formal\Proof;

use Closure;
use Pest\Formal\Dsl\VariableDeclaration;
use Pest\PendingCalls\TestCall;

/**
 * @api
 */
final class PendingProof
{
    /**
     * Pest's TestCall registers itself from __destruct(), so this reference
     * must stay alive for the lifetime of the pending proof.
     *
     * @phpstan-ignore property.onlyWritten
     */
    private readonly TestCall $test;

    public function __construct(
        TestCall $test,
        private readonly ProofDefinition $definition,
    ) {
        $this->test = $test;
    }

    public function in(string $projectDirectory): self
    {
        $this->definition->in($projectDirectory);

        return $this;
    }

    public function module(string $module): self
    {
        $this->definition->module($module);

        return $this;
    }

    public function expect(string $proposition): self
    {
        $this->definition->expect($proposition);

        return $this;
    }

    public function timeout(float $seconds): self
    {
        $this->definition->timeout($seconds);

        return $this;
    }

    /**
     * Declares named mathematical variables for a property theorem.
     */
    public function forAll(VariableDeclaration ...$bindings): self
    {
        $this->definition->forAll(...$bindings);

        return $this;
    }

    public function assuming(Closure $assumption): self
    {
        $this->definition->assuming($assumption);

        return $this;
    }

    public function that(Closure $conclusion): self
    {
        $this->definition->that($conclusion);

        return $this;
    }

    /**
     * Supplies a concrete candidate assignment for the property assumptions,
     * rechecked by DeclaredSemantics during verification.
     *
     * @param  array<string, mixed>  $assignments
     */
    public function satisfiedBy(array $assignments): self
    {
        $this->definition->satisfiedBy($assignments);

        return $this;
    }
}
