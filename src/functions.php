<?php

declare(strict_types=1);

namespace Pest\Formal;

use Closure;
use Pest\Formal\Conformance\ConformanceFailed;
use Pest\Formal\Contract\ContractCheckDefinition;
use Pest\Formal\Contract\ContractRegistry;
use Pest\Formal\Contract\PendingContract;
use Pest\Formal\Contract\PendingContractCheck;
use Pest\Formal\Counterexample\CounterexampleReplay;
use Pest\Formal\Counterexample\CounterexampleReplayFailed;
use Pest\Formal\Counterexample\MinimizationBudget;
use Pest\Formal\Conformance\RefundImplementation;
use Pest\Formal\Conformance\ScenarioConformanceRunner;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Domain\Contract\DomainContractResolver;
use Pest\Formal\Domain\Contract\DomainContractViolation;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Dsl\VariableDeclaration;
use Pest\Formal\Proof\PendingProof;
use Pest\Formal\Proof\ProofDefinition;
use Pest\Formal\Refund\ScenarioFixture;
use Pest\Formal\Witness\Witness;
use Pest\PendingCalls\TestCall;

/**
 * @internal
 */
function pestFormalTestCall(mixed $test): TestCall
{
    if (! $test instanceof TestCall) {
        throw new \LogicException('Pest did not create a test call.');
    }

    return $test;
}

if (! function_exists(__NAMESPACE__ . '\prove')) {
    /**
     * Registers a Pest test that verifies a named Lean theorem.
     *
     * The declaration must be fully qualified (for example `Formal.smoke`). By
     * default the Lean module is inferred from the declaration prefix; use
     * `->module()` when the declaration lives in another imported module.
     * @api
     */
    function prove(string $declaration, ?string $expectedProposition = null): PendingProof
    {
        $definition = new ProofDefinition($declaration, $expectedProposition);

        $test = \test("Lean proof {$declaration}", function () use ($definition): void {
            $definition->assertVerified();
        });

        return new PendingProof(pestFormalTestCall($test), $definition);
    }
}


if (! function_exists(__NAMESPACE__ . '\contract')) {
    /**
     * Declares a method contract from Pest. Clauses are combined with optional
     * Requires/Ensures attributes on the method when discover() is called.
     * Attributes are optional; without either declaration the contract stays
     * on the model-only path.
     * @api
     */
    function contract(
        string $class,
        string $method,
        ?ValueObjectMappingRegistry $mappings = null,
    ): PendingContract {
        return new PendingContract($class, $method, ContractRegistry::default(), $mappings);
    }
}

if (! function_exists(__NAMESPACE__ . '\checkContract')) {
    /**
     * Registers a Pest test that generates deterministic inputs meeting the
     * contract Requires, calls the real PHP method and checks Ensures on its
     * actual result. This is sampled test evidence, not a proof. Configure the
     * seed and add user inputs with ->seed(int) and ->withInputs([...]) or
     * ->addInput([...]).
     *
     * @param  array<array-key, mixed>  $inputs
     * @api
     */
    function checkContract(
        string $class,
        string $method,
        ?int $seed = null,
        array $inputs = [],
        ?ValueObjectMappingRegistry $mappings = null,
    ): PendingContractCheck {
        $definition = new ContractCheckDefinition($class, $method, mappings: $mappings);

        if ($seed !== null) {
            $definition->seed($seed);
        }

        if ($inputs !== []) {
            $definition->withInputs($inputs);
        }

        $test = \test("Contract check {$class}::{$method}", function () use ($definition): void {
            $result = $definition->check();
            fwrite(STDOUT, $result->describe() . PHP_EOL);
            $result->assertPassed();
            \PHPUnit\Framework\Assert::assertTrue($result->isSuccessful());
        });

        return new PendingContractCheck(pestFormalTestCall($test), $definition);
    }
}

if (! function_exists(__NAMESPACE__ . '\domainContract')) {
    /**
     * Registers a Pest test that validates domain contract attributes before
     * invoking Lean. Invalid fields, enum cases and operand types fail with
     * their PHP source locations from the shared resolver.
     * @api
     */
    function domainContract(
        string $class,
        string $method,
        ?ValueObjectMappingRegistry $registry = null,
    ): TestCall {
        $resolver = new DomainContractResolver($registry);

        $test = \test("Domain contract {$class}::{$method}", function () use ($resolver, $class, $method): void {
            $report = $resolver->validateMethod($class, $method);
            fwrite(STDOUT, $report->describe() . PHP_EOL);

            if (! $report->isValid()) {
                throw new DomainContractViolation($report);
            }

            \PHPUnit\Framework\Assert::assertTrue($report->isValid());
        });

        return pestFormalTestCall($test);
    }
}

if (! function_exists(__NAMESPACE__ . '\integer')) {
    /**
     * Declares an unbounded mathematical integer variable for forAll().
     * @api
     */
    function integer(): VariableDeclaration
    {
        return VariableDeclaration::integer();
    }
}

if (! function_exists(__NAMESPACE__ . '\finiteEnum')) {
    /**
     * Declares a variable ranging over every case of a finite PHP enum.
     * @api
     */
    function finiteEnum(string $enumClass): VariableDeclaration
    {
        return VariableDeclaration::finiteEnum($enumClass);
    }
}

if (! function_exists(__NAMESPACE__ . '\boolean')) {
    /**
     * Declares a Boolean variable for forAll().
     * @api
     */
    function boolean(): VariableDeclaration
    {
        return VariableDeclaration::boolean();
    }
}

if (! function_exists(__NAMESPACE__ . '\conform')) {
    /**
     * Registers a Pest test that replays exported scenarios against an
     * independent PHP implementation. The conformance summary is printed
     * separately from Lean theorem proof results.
     *
     * @param  (Closure(int, \Pest\Formal\Refund\Scenario, \Pest\Formal\Refund\ScenarioStep, ?string): string)|null  $replayCommand
     * @api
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
            fwrite(STDOUT, $report->summary() . PHP_EOL);

            if (! $report->isSuccessful()) {
                throw new ConformanceFailed($report);
            }

            \PHPUnit\Framework\Assert::assertTrue($report->isSuccessful());
        });

        return pestFormalTestCall($test);
    }
}

if (! function_exists(__NAMESPACE__ . '\counterexample')) {
    /**
     * Registers a Pest test that independently replays and minimizes a witness.
     * The test passes only when the witness is fresh and replays as a model
     * violation (optionally confirmed by PHP replay); stale, divergent or
     * failing replays fail with the recorded report and replay command.
     *
     * @param  (Closure(mixed...): mixed)|null  $phpPredicate
     * @api
     */
    function counterexample(
        string $name,
        PropertySpecification $property,
        Witness $witness,
        ?Closure $phpPredicate = null,
        ?MinimizationBudget $budget = null,
        ?string $replayCommand = null,
    ): TestCall {
        $test = \test("Counterexample {$name}", function () use ($property, $witness, $phpPredicate, $budget, $replayCommand): void {
            $result = (new CounterexampleReplay())->replay(
                $property,
                $witness,
                $phpPredicate,
                $budget,
                $replayCommand,
            );

            fwrite(STDOUT, $result->describe() . PHP_EOL);

            if (! $result->isRefuted()) {
                throw new CounterexampleReplayFailed($result);
            }

            \PHPUnit\Framework\Assert::assertTrue($result->isRefuted());
        });

        return pestFormalTestCall($test);
    }
}
