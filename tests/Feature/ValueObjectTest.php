<?php

declare(strict_types=1);

use Pest\Formal\Domain\ClassSourceLocator;
use Pest\Formal\Domain\DomainDefinitionException;
use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Domain\MappedType;
use Pest\Formal\Domain\ValueObjectLeanGenerator;
use Pest\Formal\Domain\ValueObjectLeanVerifier;
use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Domain\ValueObjectSemantics;
use Pest\Formal\Domain\ValueObjectValue;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationStatus;
use PestFormalFixture\Domain\Currency;
use PestFormalFixture\Domain\ExtraFieldMoney;
use PestFormalFixture\Domain\InheritedMoney;
use PestFormalFixture\Domain\Money;
use PestFormalFixture\Domain\MutableMoney;
use PestFormalFixture\Domain\NodeA;
use PestFormalFixture\Domain\NodeB;
use PestFormalFixture\Domain\NestedInner;
use PestFormalFixture\Domain\NestedOuter;
use PestFormalFixture\Domain\OtherState;
use PestFormalFixture\Domain\StringMoney;
use PestFormalFixture\Domain\TraitStateMoney;
use PestFormalFixture\Domain\SubtractionOutcomeKind;
use PestFormalFixture\Domain\WrongCurrencyMoney;

require_once __DIR__ . '/../../fixtures/domain/PaymentState.php';
require_once __DIR__ . '/../../fixtures/domain/InvalidValueObjects.php';
require_once __DIR__ . '/../../fixtures/domain/CodegenValueObjects.php';

function moneyMapping(): ValueObjectMapping
{
    return ValueObjectMapping::define(Money::class)
        ->field('minorUnits', MappedType::integer())
        ->field('currency', MappedType::enum(Currency::class))
        ->build();
}

function moneyRegistry(): ValueObjectMappingRegistry
{
    $registry = new ValueObjectMappingRegistry();
    $registry->register(moneyMapping());
    $registry->validate();

    return $registry;
}

it('defines an opt-in immutable Money mapping with structural equality', function (): void {
    $mapping = moneyMapping();

    expect($mapping->class)->toBe(Money::class);
    expect($mapping->fieldNames())->toBe(['minorUnits', 'currency']);
    expect($mapping->field('minorUnits')->type->kind->value)->toBe('integer');
    expect($mapping->field('currency')->type->kind->value)->toBe('enum');
    expect($mapping->field('currency')->type->className)->toBe(Currency::class);
    expect($mapping->field('minorUnits')->span->file)->toEndWith('fixtures/domain/PaymentState.php');
    expect($mapping->field('minorUnits')->declaredPhpType)->toBe('int');
    expect($mapping->describe())->toContain('minorUnits: int')->toContain('currency: enum ' . Currency::class);

    $registry = moneyRegistry();
    $semantics = new ValueObjectSemantics($registry);
    $left = new Money(1000, Currency::USD);
    $same = new Money(1000, Currency::USD);
    $differentAmount = new Money(999, Currency::USD);
    $differentCurrency = new Money(1000, Currency::EUR);

    expect($left)->not->toBe($same);
    expect($semantics->equals($left, $same))->toBeTrue();
    expect($semantics->equals($left, $differentAmount))->toBeFalse();
    expect($semantics->equals($left, $differentCurrency))->toBeFalse();

    $value = $semantics->value($mapping, ['minorUnits' => 1000, 'currency' => Currency::USD]);
    $sameValue = ValueObjectValue::of($mapping, ['minorUnits' => 1000, 'currency' => Currency::USD]);
    $otherValue = ValueObjectValue::of($mapping, ['minorUnits' => 1000, 'currency' => Currency::EUR]);

    expect($value->equals($sameValue, $registry))->toBeTrue();
    expect($value->equals($otherValue, $registry))->toBeFalse();
    expect($value->get('minorUnits'))->toBe(1000);
    expect($value->get('currency'))->toBe(Currency::USD);
    expect($value->toArray()['fields']['currency'])->toBe(Currency::class . '::USD');
    expect($semantics->fromObject($left)->equals($value, $registry))->toBeTrue();
});

it('rejects mutable fields, unmapped fields and implicit type conversions with locations', function (): void {
    try {
        ValueObjectMapping::define(MutableMoney::class)
            ->integer('minorUnits')
            ->enum('currency', Currency::class)
            ->build();
        $this->fail('Expected mutable fields to be rejected.');
    } catch (DomainDefinitionException $exception) {
        expect($exception->span->file)->toEndWith('fixtures/domain/InvalidValueObjects.php');
        expect($exception->span->startLine)->toBeGreaterThan(0);
        expect($exception->reason)->toContain('Mutable promoted field $minorUnits')
            ->toContain('readonly');
        expect($exception->getMessage())->toContain('InvalidValueObjects.php:');
    }

    try {
        ValueObjectMapping::define(StringMoney::class)
            ->integer('minorUnits')
            ->enum('currency', Currency::class)
            ->build();
        $this->fail('Expected a string property mapped as int to be rejected.');
    } catch (DomainDefinitionException $exception) {
        expect($exception->span->file)->toEndWith('fixtures/domain/InvalidValueObjects.php');
        expect($exception->reason)->toContain('mapping expects int')
            ->toContain('PHP declares string')
            ->toContain('implicit conversions outside the explicit mapping are rejected');
    }

    try {
        ValueObjectMapping::define(WrongCurrencyMoney::class)
            ->integer('minorUnits')
            ->enum('currency', OtherState::class)
            ->build();
        $this->fail('Expected an enum type mismatch to be rejected.');
    } catch (DomainDefinitionException $exception) {
        expect($exception->reason)->toContain('mapping expects enum ' . OtherState::class)
            ->toContain('PHP declares ' . Currency::class);
    }

    try {
        ValueObjectMapping::define(ExtraFieldMoney::class)
            ->integer('minorUnits')
            ->enum('currency', Currency::class)
            ->build();
        $this->fail('Expected an unmapped property to be rejected.');
    } catch (DomainDefinitionException $exception) {
        expect($exception->span->file)->toEndWith('fixtures/domain/InvalidValueObjects.php');
        expect($exception->reason)->toContain('Property $note')
            ->toContain('not covered by the explicit value-object mapping');
    }

    try {
        ValueObjectMapping::define(Money::class)
            ->integer('minorUnits')
            ->enum('currencyy', Currency::class)
            ->build();
        $this->fail('Expected an unknown mapped property to be rejected.');
    } catch (DomainDefinitionException $exception) {
        expect($exception->reason)->toContain('unknown property $currencyy')
            ->toContain('mapped properties: minorUnits, currency');
        expect($exception->span->file)->toBe(__FILE__);
    }

    $mapping = moneyMapping();

    foreach ([
        [['minorUnits' => '1000', 'currency' => Currency::USD], 'Field minorUnits'],
        [['minorUnits' => true, 'currency' => Currency::USD], 'Field minorUnits'],
        [['minorUnits' => 1000, 'currency' => 'USD'], 'Field currency'],
        [['minorUnits' => 1000, 'currency' => OtherState::Open], 'Field currency'],
        [['minorUnits' => 1000], 'Missing mapped field currency'],
        [['minorUnits' => 1000, 'currency' => Currency::USD, 'extra' => 1], 'Unknown field extra'],
    ] as [$values, $expectedMessage]) {
        try {
            ValueObjectValue::of($mapping, $values);
            $this->fail("Expected rejected field values: {$expectedMessage}");
        } catch (DomainDefinitionException $exception) {
            expect($exception->reason)->toContain($expectedMessage);
            expect($exception->span->file)->toEndWith('fixtures/domain/PaymentState.php');
        }
    }
});

it('rejects unknown integer-keyed fields with a domain definition error', function (): void {
    $mapping = moneyMapping();

    expect(fn() => ValueObjectValue::of($mapping, [0 => 1]))
        ->toThrow(DomainDefinitionException::class, 'Unknown field 0');
});

it('rejects unmapped nested value objects and cyclic mappings with field locations', function (): void {
    $registry = new ValueObjectMappingRegistry();
    $nodeA = ValueObjectMapping::define(NodeA::class)->valueObject('next', NodeB::class)->build($registry);

    try {
        $registry->validate();
        $this->fail('Expected an unmapped nested value object to be rejected.');
    } catch (DomainDefinitionException $exception) {
        expect($exception->span->file)->toEndWith('fixtures/domain/InvalidValueObjects.php');
        expect($exception->reason)->toContain('references unmapped value object ' . NodeB::class)
            ->toContain('register an explicit mapping');
    }

    $cyclic = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(NodeA::class)->valueObject('next', NodeB::class)->build($cyclic);
    ValueObjectMapping::define(NodeB::class)->valueObject('next', NodeA::class)->build($cyclic);

    try {
        $cyclic->validate();
        $this->fail('Expected a cyclic value-object mapping to be rejected.');
    } catch (DomainDefinitionException $exception) {
        expect($exception->span->file)->toEndWith('fixtures/domain/InvalidValueObjects.php');
        expect($exception->span->startLine)->toBeGreaterThan(0);
        expect($exception->reason)->toContain('Cyclic value-object field mapping')
            ->toContain(NodeA::class)
            ->toContain(NodeB::class)
            ->toContain('->');
    }

    expect($nodeA->field('next')->type->equals(MappedType::valueObject(NodeB::class)))->toBeTrue();
});

it('rejects trait state on mapped value objects fail-closed', function (): void {
    $mapping = ValueObjectMapping::define(TraitStateMoney::class);

    try {
        $mapping
            ->integer('minorUnits')
            ->enum('currency', Currency::class)
            ->build();
        $this->fail('Expected trait state to be rejected.');
    } catch (DomainDefinitionException $exception) {
        expect($exception->span->file)->toEndWith('fixtures/domain/InvalidValueObjects.php');
        expect($exception->span->startLine)->toBeGreaterThan(0);
        expect($exception->reason)->toContain('uses trait')
            ->toContain('HiddenMutableState')
            ->toContain('trait state is not supported')
            ->toContain('structural equality must cover every field');
    }
});

it('rejects mapped value objects that inherit state from a parent class', function (): void {
    try {
        ValueObjectMapping::define(InheritedMoney::class)
            ->integer('minorUnits')
            ->enum('currency', Currency::class)
            ->build();
        $this->fail('Expected inherited value-object state to be rejected.');
    } catch (DomainDefinitionException $exception) {
        expect($exception->span->file)->toEndWith('fixtures/domain/InvalidValueObjects.php');
        expect($exception->reason)->toContain('InheritedMoney extends PestFormalFixture\\Domain\\MutableBase')
            ->toContain('inherited state is not supported')
            ->toContain('structural equality must cover every field');
    }
});

it('checks same-currency subtraction and explicit currency mismatch outcomes in PHP', function (): void {
    $sameCurrency = (new Money(1000, Currency::USD))->subtract(new Money(400, Currency::USD));

    expect($sameCurrency->kind)->toBe(SubtractionOutcomeKind::Ok);
    expect($sameCurrency->money)->toBeInstanceOf(Money::class);
    expect($sameCurrency->money?->minorUnits)->toBe(600);
    expect($sameCurrency->money?->currency)->toBe(Currency::USD);
    expect($sameCurrency->leftCurrency)->toBeNull();
    expect($sameCurrency->rightCurrency)->toBeNull();

    $mismatch = (new Money(1000, Currency::USD))->subtract(new Money(400, Currency::EUR));

    expect($mismatch->kind)->toBe(SubtractionOutcomeKind::CurrencyMismatch);
    expect($mismatch->money)->toBeNull();
    expect($mismatch->leftCurrency)->toBe(Currency::USD);
    expect($mismatch->rightCurrency)->toBe(Currency::EUR);
});

it('orders nested value-object declarations before their dependents and verifies them in Lean', function (): void {
    $registry = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(NestedInner::class)->integer('value')->build($registry);
    $outer = ValueObjectMapping::define(NestedOuter::class)
        ->valueObject('inner', NestedInner::class)
        ->build($registry);
    $registry->validate();

    $generated = (new ValueObjectLeanGenerator())->generate($outer, $registry);
    $innerPosition = strpos($generated->source, 'structure PestFormalValueObject_NestedInner where');
    $outerPosition = strpos($generated->source, 'structure PestFormalValueObject_NestedOuter where');

    expect($innerPosition)->not->toBeFalse();
    expect($outerPosition)->not->toBeFalse();
    expect($innerPosition)->toBeLessThan($outerPosition);
    expect($generated->declarations)->toBe([
        'PestFormalGeneratedDomain.PestFormalValueObject_NestedInner.ext_eq',
        'PestFormalGeneratedDomain.PestFormalValueObject_NestedOuter.ext_eq',
    ]);

    $report = (new ValueObjectLeanVerifier())->verify(
        $outer,
        $registry,
        temporaryBaseDirectory: Tools::buildDirectory('value-object-nested-lean'),
    );

    expect($report->isVerified())->toBeTrue($report->describe());
    expect($report->resultsByType()['NestedInner']->status)->toBe(VerificationStatus::Verified);
    expect($report->resultsByType()['NestedOuter']->status)->toBe(VerificationStatus::Verified);
})->group('lean');

it('rejects cyclic nested value-object mappings before generating Lean', function (): void {
    $registry = new ValueObjectMappingRegistry();
    $nodeA = ValueObjectMapping::define(NodeA::class)->valueObject('next', NodeB::class)->build($registry);
    ValueObjectMapping::define(NodeB::class)->valueObject('next', NodeA::class)->build($registry);

    expect(fn() => (new ValueObjectLeanGenerator())->generate($nodeA, $registry))
        ->toThrow(DomainDefinitionException::class, 'Cyclic value-object field mapping');
});

it('accepts the optional source locator constructor argument for backward compatibility', function (): void {
    $mapping = moneyMapping();
    $named = (new ValueObjectLeanGenerator(locator: new ClassSourceLocator()))->generate($mapping);
    $positional = (new ValueObjectLeanGenerator(new ClassSourceLocator()))->generate($mapping);

    expect($named->rootType)->toBe('PestFormalValueObject_Money');
    expect($named->source)->toContain('structure PestFormalValueObject_Money where');
    expect($named->declarations)->toBe(['PestFormalGeneratedDomain.PestFormalValueObject_Money.ext_eq']);
    expect($positional->source)->toBe($named->source);
});

it('generates and Lean-verifies field-wise structural equality from the Money mapping', function (): void {
    $mapping = moneyMapping();
    $generated = (new ValueObjectLeanGenerator())->generate($mapping);

    expect($generated->source)
        ->toContain('inductive PestFormalEnum_Currency where')
        ->toContain('| case_usd')
        ->toContain('| case_eur')
        ->toContain('structure PestFormalValueObject_Money where')
        ->toContain('field_minorUnits : Int')
        ->toContain('field_currency : PestFormalEnum_Currency')
        ->toContain('deriving DecidableEq, BEq, Repr')
        ->toContain('theorem PestFormalValueObject_Money.ext_eq')
        ->toContain('cases a')
        ->toContain('simp_all');
    expect($generated->rootType)->toBe('PestFormalValueObject_Money');
    expect($generated->leanFieldNames)->toBe(['minorUnits' => 'field_minorUnits', 'currency' => 'field_currency']);
    expect($generated->declarations)->toBe(['PestFormalGeneratedDomain.PestFormalValueObject_Money.ext_eq']);

    $report = (new ValueObjectLeanVerifier())->verify(
        $mapping,
        temporaryBaseDirectory: Tools::buildDirectory('value-object-lean'),
    );

    expect($report->isVerified())->toBeTrue($report->describe());
    expect($report->describe())->toContain('Money')->toContain('Model-only')->toContain('verified');
    expect($report->resultsByType()['Money']->status)->toBe(VerificationStatus::Verified);
    expect(FiniteEnum::fromClass(Currency::class)->caseNames())->toBe(['USD', 'EUR']);
})->group('lean');

it('proves same-currency subtraction, mismatch outcomes and structural equality in Lean', function (): void {
    $project = new LeanProject(Tools::root(), 'Formal.Money');
    $theorems = [
        'Formal.Money.subtract_same_currency',
        'Formal.Money.subtract_currency_mismatch',
        'Formal.Money.same_currency_subtraction',
        'Formal.Money.explicit_currency_mismatch_outcome',
        'Formal.Money.structural_equality_not_identity',
        'Formal.Money.different_currency_not_equal',
    ];
    $verifier = new TheoremVerifier();

    foreach ($theorems as $declaration) {
        $result = $verifier->verify($project, $declaration);
        expect($result->status)->toBe(VerificationStatus::Verified, $declaration . ': ' . $result->describe());
        expect($result->isVerified())->toBeTrue($declaration);
        expect($result->disallowedAxioms)->toBe([], $declaration);
    }
})->group('lean');

it('documents immutable value objects, explicit mappings and structural equality', function (): void {
    $documentation = (string) file_get_contents(Tools::root() . '/docs/domain-types.md');
    $readme = (string) file_get_contents(Tools::root() . '/README.md');

    expect($documentation)->toContain('Immutable value objects and explicit field mappings')
        ->toContain('minor units')
        ->toContain('Currency')
        ->toContain('ValueObjectMapping')
        ->toContain('Structural equality')
        ->toContain('mutable')
        ->toContain('cyclic')
        ->toContain('implicit conversions')
        ->toContain('same-currency subtraction')
        ->toContain('currencyMismatch');
    expect($readme)->toContain('docs/domain-types.md');
});


it('prefixes value-object types and fields to avoid Lean keywords and generated declarations', function (): void {
    $mapping = ValueObjectMapping::define(\PestFormalFixture\Domain\Collisions\Type::class)
        ->integer('rec')
        ->integer('mk')
        ->build();
    $generated = (new ValueObjectLeanGenerator())->generate($mapping);

    expect($generated->source)
        ->toContain('structure PestFormalValueObject_Type where')
        ->toContain('field_rec : Int')
        ->toContain('field_mk : Int')
        ->toContain('theorem PestFormalValueObject_Type.ext_eq')
        ->not->toContain('structure Type where');
    expect($generated->rootType)->toBe('PestFormalValueObject_Type');
    expect($generated->leanFieldNames)->toBe(['rec' => 'field_rec', 'mk' => 'field_mk']);
    expect($generated->declarations)->toBe(['PestFormalGeneratedDomain.PestFormalValueObject_Type.ext_eq']);
    expect($generated->declarationFor('Type'))->toBe('PestFormalGeneratedDomain.PestFormalValueObject_Type.ext_eq');
    expect($generated->declarationFor('PestFormalValueObject_Type'))->toBe('PestFormalGeneratedDomain.PestFormalValueObject_Type.ext_eq');

    $report = (new ValueObjectLeanVerifier())->verify(
        $mapping,
        temporaryBaseDirectory: Tools::buildDirectory('value-object-lean-collisions'),
    );

    expect($report->isVerified())->toBeTrue($report->describe());
    expect($report->resultsByType()['Type']->status)->toBe(VerificationStatus::Verified);
})->group('lean');
