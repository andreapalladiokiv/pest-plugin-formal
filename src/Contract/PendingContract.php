<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Closure;
use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;

/**
 * Fluent Pest declaration for a method contract. Clauses are registered in the
 * contract registry and may be combined with PHP attributes on the method;
 * discover() fails closed if the two declarations conflict.
 *
 * @api
 */
final class PendingContract
{
    private ?ValueObjectMappingRegistry $mappings;

    public function __construct(
        private readonly string $class,
        private readonly string $method,
        private readonly ContractRegistry $registry,
        ?ValueObjectMappingRegistry $mappings = null,
    ) {
        $this->mappings = $mappings;
    }

    public function mapping(ValueObjectMapping $mapping): self
    {
        $this->mappings ??= new ValueObjectMappingRegistry();
        $this->mappings->register($mapping);

        return $this;
    }

    public function mappings(ValueObjectMappingRegistry $mappings): self
    {
        $this->mappings = $mappings;

        return $this;
    }

    public function requires(Closure ...$conditions): self
    {
        foreach ($conditions as $condition) {
            $this->registry->addClause($this->class, $this->method, ContractClauseKind::Requires, $condition);
        }

        return $this;
    }

    public function ensures(Closure ...$conditions): self
    {
        foreach ($conditions as $condition) {
            $this->registry->addClause($this->class, $this->method, ContractClauseKind::Ensures, $condition);
        }

        return $this;
    }

    public function discover(): MethodContract
    {
        return (new MethodContractDiscovery($this->registry, mappings: $this->mappings))->discover($this->class, $this->method);
    }
}
