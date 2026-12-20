<?php

declare(strict_types=1);

namespace Pest\Formal;

use Pest\Formal\Dsl\VariableDeclaration;
use Pest\Formal\Proof\PendingProof;
use Pest\Formal\Proof\ProofDefinition;
use Pest\PendingCalls\TestCall;

if (! function_exists(__NAMESPACE__.'\prove')) {
    /**
     * Registers a Pest test that verifies a named Lean theorem.
     *
     * The declaration must be fully qualified (for example `Formal.smoke`). By
     * default the Lean module is inferred from the declaration prefix; use
     * `->module()` when the declaration lives in another imported module.
     */
    function prove(string $declaration, ?string $expectedProposition = null): PendingProof
    {
        $definition = new ProofDefinition($declaration, $expectedProposition);

        $test = \test("Lean proof {$declaration}", function () use ($definition): void {
            $definition->assertVerified();
        });

        if (! $test instanceof TestCall) {
            throw new \LogicException('Pest did not create a proof test call.');
        }

        return new PendingProof($test, $definition);
    }
}

if (! function_exists(__NAMESPACE__.'\integer')) {
    /**
     * Declares an unbounded mathematical integer variable for forAll().
     */
    function integer(): VariableDeclaration
    {
        return VariableDeclaration::integer();
    }
}

if (! function_exists(__NAMESPACE__.'\boolean')) {
    /**
     * Declares a Boolean variable for forAll().
     */
    function boolean(): VariableDeclaration
    {
        return VariableDeclaration::boolean();
    }
}
