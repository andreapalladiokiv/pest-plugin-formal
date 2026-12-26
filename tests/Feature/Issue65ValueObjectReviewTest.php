<?php

declare(strict_types=1);

use Money\Currency;
use Money\Money;
use Pest\Formal\Contract\ContractChecker;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Domain\Contract\DomainContractResolver;
use Pest\Formal\Domain\DomainDefinitionException;
use Pest\Formal\Domain\MappedType;
use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Domain\ValueObjectSemantics;
use Pest\Formal\Domain\ValueObjectValue;
use PestFormalFixture\Domain\Issue65\ConstructorStringAmount;
use PestFormalFixture\Domain\Issue65\ExplicitOptionalConstructorAmount;
use PestFormalFixture\Domain\Issue65\ExplicitRequiredConstructorAmount;
use PestFormalFixture\Domain\Issue65\FactoryStringAmount;
use PestFormalFixture\Domain\Issue65\MappedOptionalAmount;
use PestFormalFixture\Domain\Issue65\MappedRequiredAmount;
use PestFormalFixture\Domain\Issue65\MoneyScaler;
use PestFormalFixture\Domain\Issue65\NonCanonicalStringAmount;
use PestFormalFixture\Domain\Issue65\WrongMoneyScaler;

require_once __DIR__ . '/../../fixtures/domain/Issue65ReviewValueObjects.php';

function issue65MoneyRegistry(): ValueObjectMappingRegistry
{
    $registry = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(Money::class)
        ->field('amount', MappedType::integer(), property: 'amount', accessor: 'getAmount')
        ->factory(static fn(int $amount): Money => new Money($amount, new Currency('USD')))
        ->build($registry);

    return $registry;
}

it('maps the real Money class with no-state traits, canonical numeric string accessors and a factory', function (): void {
    $registry = issue65MoneyRegistry();
    $mapping = $registry->mapping(Money::class);

    expect($mapping)->not->toBeNull();
    expect($mapping?->field('amount')->declaredPhpType)->toBe('string');
    expect($mapping?->field('amount')->accessor)->toBe('getAmount');
    expect($mapping?->factoryClosure)->not->toBeNull();
    expect($mapping?->describe())
        ->toContain('value object Money\\Money')
        ->toContain('accessor getAmount()')
        ->toContain('via closure factory');

    $semantics = new ValueObjectSemantics($registry);
    $money = new Money(12345, new Currency('USD'));
    $value = $semantics->fromObject($money);

    expect($value->get('amount'))->toBe(12345);
    $roundTrip = $semantics->toObject($value);
    expect($roundTrip)->toBeInstanceOf(Money::class);
    expect($roundTrip instanceof Money ? $roundTrip->getAmount() : null)->toBe('12345');
    expect($roundTrip instanceof Money ? $roundTrip->getCurrency()->getCode() : null)->toBe('USD');

    $discovery = new MethodContractDiscovery(mappings: $registry);
    $contract = $discovery->discover(MoneyScaler::class, 'add');
    expect($contract->parameters[0]->valueObjectClass)->toBe(Money::class);
    expect($contract->ensures[0]->format())
        ->toBe('($this->add($left, $right)->amount === ($left->amount + $right->amount))');

    $checker = new ContractChecker(mappings: $registry);
    $passing = $checker->check(MoneyScaler::class, 'add', seed: 1);
    expect($passing->isSuccessful())->toBeTrue($passing->describe());
    expect($passing->evidence->details['checkedSamples'])->toBeGreaterThan(0);

    $wrong = $checker->check(WrongMoneyScaler::class, 'add', seed: 1);
    expect($wrong->isSuccessful())->toBeFalse();
    expect($wrong->evidence->details['failure']['kind'])->toBe('postcondition');

    $domain = (new DomainContractResolver($registry))->validateMethod(MoneyScaler::class, 'add');
    expect($domain->isValid())->toBeTrue($domain->describe());
});

it('maps constructor/factory canonical string amounts and rejects non-canonical integer strings', function (): void {
    $registry = new ValueObjectMappingRegistry();
    $constructorMapping = ValueObjectMapping::define(ConstructorStringAmount::class)
        ->integer('amount', accessor: 'amount')
        ->build($registry);
    $factoryMapping = ValueObjectMapping::define(FactoryStringAmount::class)
        ->integer('amount', accessor: 'amount')
        ->factory('of')
        ->build($registry);
    ValueObjectMapping::define(NonCanonicalStringAmount::class)
        ->integer('amount', accessor: 'amount')
        ->build($registry);

    foreach ([
        [$constructorMapping, new ConstructorStringAmount('123'), 123],
        [$factoryMapping, FactoryStringAmount::of('456'), 456],
    ] as [$mapping, $object, $expectedAmount]) {
        $value = ValueObjectValue::fromObject($object, $registry);
        expect($value->get('amount'))->toBe($expectedAmount);
        $rebuilt = $value->toObject($registry);
        expect($rebuilt)->toBeInstanceOf($mapping->class);
        expect($rebuilt instanceof ConstructorStringAmount || $rebuilt instanceof FactoryStringAmount ? (int) $rebuilt->amount() : null)
            ->toBe($expectedAmount);
    }

    expect(fn() => ValueObjectValue::fromObject(new NonCanonicalStringAmount('001'), $registry))
        ->toThrow(DomainDefinitionException::class, 'non-canonical integer string');
});

it('uses default values for unmapped optional constructor parameters and rejects required unmapped ones', function (): void {
    $registry = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(ExplicitOptionalConstructorAmount::class)
        ->integer('units', accessor: 'units')
        ->build($registry);
    $explicit = (new ContractChecker(mappings: $registry))->check(
        ExplicitOptionalConstructorAmount::class,
        'read',
        seed: 0,
    );
    expect($explicit->isSuccessful())->toBeTrue($explicit->describe());
    expect($explicit->evidence->details['discardedSamples'])->toBe(0);

    $mappedRegistry = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(MappedOptionalAmount::class)
        ->integer('units', accessor: 'units')
        ->build($mappedRegistry);
    $mapped = (new ContractChecker(mappings: $mappedRegistry))->check(MappedOptionalAmount::class, 'read', seed: 0);
    expect($mapped->isSuccessful())->toBeTrue($mapped->describe());
    expect($mapped->evidence->details['discardedSamples'])->toBe(0);

    expect(fn() => ValueObjectMapping::define(ExplicitRequiredConstructorAmount::class)
        ->integer('units', accessor: 'units')
        ->build())->toThrow(DomainDefinitionException::class, '$note');

    expect(fn() => ValueObjectMapping::define(MappedRequiredAmount::class)
        ->integer('units', accessor: 'units')
        ->build())->toThrow(DomainDefinitionException::class, '$note');
});
