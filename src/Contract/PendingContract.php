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

    /**
     * Declares the closure parameter that carries the method receiver, the
     * object the method is called on (`$this` in attributes). The given name
     * must not collide with a method parameter. In Requires closures it can
     * appear wherever a parameter appears; in Ensures closures the first
     * parameter remains the result and the receiver parameter follows it.
     */
    public function receiver(string $parameter = 'receiver'): self
    {
        $this->registry->setReceiver($this->class, $this->method, $parameter);

        return $this;
    }

    public function withReceiver(string $parameter = 'receiver'): self
    {
        return $this->receiver($parameter);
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
