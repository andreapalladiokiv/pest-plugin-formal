<?php

declare(strict_types=1);

namespace Pest\Formal;

use Closure;
use Pest\Formal\Conformance\ConformanceFailed;
use Pest\Formal\Conformance\RefundImplementation;
use Pest\Formal\Conformance\ScenarioConformanceRunner;
use Pest\Formal\Dsl\VariableDeclaration;
use Pest\Formal\Proof\PendingProof;
use Pest\Formal\Proof\ProofDefinition;
use Pest\Formal\Refund\ScenarioFixture;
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

if (! function_exists(__NAMESPACE__.'\conform')) {
    /**
     * Registers a Pest test that replays exported scenarios against an
     * independent PHP implementation. The conformance summary is printed
     * separately from Lean theorem proof results.
     *
     * @param  (Closure(int, \Pest\Formal\Refund\Scenario, \Pest\Formal\Refund\ScenarioStep, ?string): string)|null  $replayCommand
     */
    function conform(
        string $name,
        ScenarioFixture $fixture,
        RefundImplementation $implementation,
        ?string $fixturePath = null,
        ?Closure $replayCommand = null,
    ): TestCall {
        $test = \test("Conformance {$name}", function () use ($fixture, $implementation, $fixturePath, $replayCommand): void {
            $report = (new ScenarioConformanceRunner($replayCommand))->run($fixture, $implementation, $fixturePath);
            fwrite(STDOUT, $report->summary().PHP_EOL);

            if (! $report->isSuccessful()) {
                throw new ConformanceFailed($report);
            }

            \PHPUnit\Framework\Assert::assertTrue(true);
        });

        if (! $test instanceof TestCall) {
            throw new \LogicException('Pest did not create a conformance test call.');
        }

        return $test;
    }
}
