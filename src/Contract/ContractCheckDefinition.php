<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;

/**
 * Chainable configuration and programmatic entry point for checkContract().
 * `seed()` controls deterministic input generation and `withInputs()` /
 * `addInput()` add user-provided inputs (each an associative array naming every
 * method parameter). Parameters may be ints, bools or enum cases; calls are
 * not proof and the method must be free of side effects.
 *
 * @api
 */
final class ContractCheckDefinition
{
    private int $seed = ContractInputGenerator::DEFAULT_SEED;

    /** @var list<array<array-key, mixed>> */
    private array $extraInputs = [];

    private ?ContractChecker $checker;

    private ValueObjectMappingRegistry $mappings;

    public function __construct(
        private readonly string $class,
        private readonly string $method,
        ?ContractChecker $checker = null,
        ?ValueObjectMappingRegistry $mappings = null,
    ) {
        $this->checker = $checker;
        $this->mappings = $mappings ?? new ValueObjectMappingRegistry();
    }

    public function mapping(ValueObjectMapping $mapping): self
    {
        $this->mappings->register($mapping);

        return $this;
    }

    public function mappings(ValueObjectMappingRegistry $mappings): self
    {
        $this->mappings = $mappings;

        return $this;
    }

    public function seed(int $seed): self
    {
        $this->seed = $seed;

        return $this;
    }

    public function withSeed(int $seed): self
    {
        return $this->seed($seed);
    }

    /**
     * Adds one or more user inputs. A list of assignment arrays adds each
     * assignment; a single associative assignment array adds one input.
     *
     * @param  array<array-key, mixed>  $inputs
     */
    public function withInputs(array $inputs): self
    {
        if ($inputs === []) {
            return $this;
        }

        if (array_is_list($inputs) && is_array($inputs[0] ?? null)) {
            foreach ($inputs as $input) {
                if (! is_array($input)) {
                    throw new \InvalidArgumentException('checkContract() inputs must be associative arrays of parameter assignments.');
                }

                $this->extraInputs[] = $input;
            }

            return $this;
        }

        $this->extraInputs[] = $inputs;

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
        $this->extraInputs[] = $input;

        return $this;
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    public function input(array $input): self
    {
        return $this->addInput($input);
    }

    public function check(): ContractCheckResult
    {
        $checker = $this->checker ?? new ContractChecker(mappings: $this->mappings);

        return $checker->check($this->class, $this->method, $this->seed, $this->extraInputs);
    }

    public function assertPassed(): ContractCheckResult
    {
        $result = $this->check();
        $result->assertPassed();

        return $result;
    }

    public function seedValue(): int
    {
        return $this->seed;
    }
}
