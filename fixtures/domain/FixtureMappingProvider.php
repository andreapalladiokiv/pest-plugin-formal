<?php

declare(strict_types=1);

namespace PestFormalFixture\Domain;

use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingProvider;
use Pest\Formal\Domain\ValueObjectMappingRegistry;

final class FixtureMappingProvider implements ValueObjectMappingProvider
{
    public function register(ValueObjectMappingRegistry $registry): void
    {
        ValueObjectMapping::define(Money::class)
            ->integer('minorUnits')
            ->enum('currency', Currency::class)
            ->build($registry);
    }
}
