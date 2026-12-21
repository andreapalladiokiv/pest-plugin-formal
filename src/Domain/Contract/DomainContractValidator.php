<?php

declare(strict_types=1);

namespace Pest\Formal\Domain\Contract;

use Pest\Formal\Domain\ValueObjectMappingRegistry;

/**
 * Pest-facing validation adapter. It delegates all name, field, enum-case and
 * operand-type resolution to the shared DomainContractResolver used by the
 * optional PHPStan rule.
  * @api
  */
final class DomainContractValidator
{
    private readonly DomainContractResolver $resolver;

    public function __construct(
        ?ValueObjectMappingRegistry $registry = null,
        ?DomainContractResolver $resolver = null,
    ) {
        $this->resolver = $resolver ?? new DomainContractResolver($registry);
    }

    public function validate(string $class, string $method): DomainContractReport
    {
        return $this->resolver->validateMethod($class, $method);
    }

    public function assertValid(string $class, string $method): DomainContractReport
    {
        $report = $this->validate($class, $method);
        $report->assertValid();

        return $report;
    }

    public function resolver(): DomainContractResolver
    {
        return $this->resolver;
    }
}
