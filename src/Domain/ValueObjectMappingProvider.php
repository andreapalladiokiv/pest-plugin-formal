<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

/**
 * Optional provider hook used by integrations such as the PHPStan rule to
 * register explicit value-object mappings without implicit discovery.
  * @api
  */
interface ValueObjectMappingProvider
{
    public function register(ValueObjectMappingRegistry $registry): void;
}
