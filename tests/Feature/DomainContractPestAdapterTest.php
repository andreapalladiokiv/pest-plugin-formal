<?php

declare(strict_types=1);

use Pest\Formal\Domain\ValueObjectMappingRegistry;
use PestFormalFixture\Domain\FixtureMappingProvider;
use PestFormalFixture\Domain\MoneyLedger;

use function Pest\Formal\domainContract;

require_once __DIR__ . '/../../fixtures/domain/PaymentState.php';
require_once __DIR__ . '/../../fixtures/domain/FixtureMappingProvider.php';
require_once __DIR__ . '/../../fixtures/domain/DomainContracts.php';

$registry = new ValueObjectMappingRegistry();
(new FixtureMappingProvider())->register($registry);

domainContract(MoneyLedger::class, 'subtractSameCurrency', $registry);
