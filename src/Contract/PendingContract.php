<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Closure;

/**
 * Fluent Pest declaration for a method contract. Clauses are registered in the
 * contract registry and may be combined with PHP attributes on the method;
 * discover() fails closed if the two declarations conflict.
 *
 * @api
 */
final class PendingContract
{
    public function __construct(
        private readonly string $class,
        private readonly string $method,
        private readonly ContractRegistry $registry,
    ) {}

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
        return (new MethodContractDiscovery($this->registry))->discover($this->class, $this->method);
    }
}
