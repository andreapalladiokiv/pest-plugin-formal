<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\PendingCalls\TestCall;

/**
 * Fluent Pest declaration returned by checkContract(). Configure the
 * deterministic seed and additional inputs before Pest runs the registered
 * test; the test is sampled evidence, not a proof.
 *
 * @api
 */
final class PendingContractCheck
{
    /**
     * Pest's TestCall registers itself from __destruct(), so this reference
     * must stay alive for the lifetime of the pending contract check.
     *
     * @phpstan-ignore property.onlyWritten
     */
    private readonly TestCall $test;

    public function __construct(
        TestCall $test,
        private readonly ContractCheckDefinition $definition,
    ) {
        $this->test = $test;
    }

    public function seed(int $seed): self
    {
        $this->definition->seed($seed);

        return $this;
    }

    public function withSeed(int $seed): self
    {
        return $this->seed($seed);
    }

    /**
     * @param  array<array-key, mixed>  $inputs
     */
    public function withInputs(array $inputs): self
    {
        $this->definition->withInputs($inputs);

        return $this;
    }

    /**
     * @param  array<array-key, mixed>  $inputs
     */
    public function inputs(array $inputs): self
    {
        return $this->withInputs($inputs);
    }

    /**
     * @param  array<array-key, mixed>  $inputs
     */
    public function addInputs(array $inputs): self
    {
        return $this->withInputs($inputs);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    public function addInput(array $input): self
    {
        $this->definition->addInput($input);

        return $this;
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    public function input(array $input): self
    {
        return $this->addInput($input);
    }

    public function mapping(ValueObjectMapping $mapping): self
    {
        $this->definition->mapping($mapping);

        return $this;
    }

    public function mappings(ValueObjectMappingRegistry $mappings): self
    {
        $this->definition->mappings($mappings);

        return $this;
    }

    public function check(): ContractCheckResult
    {
        return $this->definition->check();
    }
}
