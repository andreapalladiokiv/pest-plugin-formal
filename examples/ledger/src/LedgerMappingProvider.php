<?php

declare(strict_types=1);

namespace Example\Ledger;

use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingProvider;
use Pest\Formal\Domain\ValueObjectMappingRegistry;

final class LedgerMappingProvider implements ValueObjectMappingProvider
{
    public function register(ValueObjectMappingRegistry $registry): void
    {
        ValueObjectMapping::define(Money::class)
            ->integer('minorUnits')
            ->enum('currency', Currency::class)
            ->build($registry);

        ValueObjectMapping::define(Entry::class)
            ->enum('account', Account::class)
            ->valueObject('amount', Money::class)
            ->build($registry);

        ValueObjectMapping::define(Transaction::class)
            ->integer('id')
            ->valueObject('debit', Entry::class)
            ->valueObject('credit', Entry::class)
            ->build($registry);
    }
}
