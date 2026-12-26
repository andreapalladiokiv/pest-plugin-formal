<?php

declare(strict_types=1);

use Pest\Formal\Contract\ContractCheckDefinition;
use Pest\Formal\Contract\ContractChecker;
use Pest\Formal\Contract\ContractRegistry;
use Pest\Formal\Contract\ContractInputGenerator;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Counterexample\MinimizationResult;
use Pest\Formal\Domain\Contract\DomainContractResolver;
use Pest\Formal\Domain\DomainDefinitionException;
use Pest\Formal\Domain\MappedType;
use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Domain\ValueObjectSemantics;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BinaryOperator;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\ResultExpression;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableReference;
use Pest\Formal\Obligation\LeanObligationGenerator;
use Pest\Formal\Report\ContractEvidenceKind;
use Pest\Formal\Report\ContractEvidenceReporter;
use Pest\Formal\Semantics\DeclaredSemantics;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Verification\VerificationResult;
use Pest\Formal\Verification\VerificationStatus;
use PestFormalFixture\Domain\Issue63\NonConstantMultiplicationContract;
use PestFormalFixture\Domain\Issue63\PercentageMoneyContract;
use PestFormalFixture\ValueObjectContracts\Currency;
use PestFormalFixture\ValueObjectContracts\CurrencyInspection;
use PestFormalFixture\ValueObjectContracts\CurrencyRequiredMoneyCalculator;
use PestFormalFixture\ValueObjectContracts\HiddenMoney;
use PestFormalFixture\ValueObjectContracts\HiddenMoneyLedger;
use PestFormalFixture\ValueObjectContracts\InnerAmount;
use PestFormalFixture\ValueObjectContracts\Money;
use PestFormalFixture\ValueObjectContracts\MoneyCalculator;
use PestFormalFixture\ValueObjectContracts\MoneyFactory;
use PestFormalFixture\ValueObjectContracts\MoneyInspection;
use PestFormalFixture\ValueObjectContracts\NestedAmountCalculator;
use PestFormalFixture\ValueObjectContracts\NonLiteralMultiplicationContract;
use PestFormalFixture\ValueObjectContracts\OuterAmount;
use PestFormalFixture\ValueObjectContracts\OtherCallMoneyCalculator;
use PestFormalFixture\ValueObjectContracts\PercentageFee;
use PestFormalFixture\ValueObjectContracts\PositiveMoney;
use PestFormalFixture\ValueObjectContracts\PositiveMoneyAdder;
use PestFormalFixture\ValueObjectContracts\ShrinkableMoneyCalculator;
use PestFormalFixture\ValueObjectContracts\WrongMoneyCalculator;
use PestFormalFixture\ValueObjectContracts\WrongPercentageFee;

use function Pest\Formal\contract;

require_once __DIR__ . '/../../fixtures/contracts/ValueObjectContractMethods.php';
require_once __DIR__ . '/../../fixtures/domain/PaymentState.php';
require_once __DIR__ . '/../../fixtures/domain/Issue63DomainContracts.php';

function issue63FixtureFile(): string
{
    return realpath(__DIR__ . '/../../fixtures/contracts/ValueObjectContractMethods.php')
        ?: __DIR__ . '/../../fixtures/contracts/ValueObjectContractMethods.php';
}

function issue63Mappings(): ValueObjectMappingRegistry
{
    $registry = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(Money::class)
        ->integer('minorUnits')
        ->enum('currency', Currency::class)
        ->build($registry);
    ValueObjectMapping::define(PositiveMoney::class)
        ->integer('minorUnits')
        ->enum('currency', Currency::class)
        ->build($registry);
    ValueObjectMapping::define(InnerAmount::class)
        ->integer('value')
        ->build($registry);
    ValueObjectMapping::define(OuterAmount::class)
        ->valueObject('inner', InnerAmount::class)
        ->build($registry);
    ValueObjectMapping::define(HiddenMoney::class)
        ->field('minorUnits', MappedType::integer(), property: 'amount', accessor: 'amount')
        ->field('currency', MappedType::enum(Currency::class), accessor: 'currency')
        ->factory('of')
        ->build($registry);

    return $registry;
}

it('discovers and checks a correct Money method with a currency enum over generated inputs', function (): void {
    $mappings = issue63Mappings();
    $contract = (new MethodContractDiscovery(mappings: $mappings))->discover(MoneyCalculator::class, 'subtract');

    expect($contract->parameters[0]->type)->toBe(ExpressionType::ValueObject);
    expect($contract->parameters[0]->valueObjectClass)->toBe(Money::class);
    expect($contract->parameters[1]->valueObjectClass)->toBe(Money::class);
    expect($contract->result->type)->toBe(ExpressionType::ValueObject);
    expect($contract->result->valueObjectClass)->toBe(Money::class);
    expect($contract->requires[0]->format())
        ->toContain('($left->currency === $right->currency)')
        ->toContain('((-1000) <= $left->minorUnits)')
        ->toContain('($right->minorUnits <= 1000)');
    expect($contract->ensures[0]->format())
        ->toBe('($this->subtract($left, $right)->minorUnits === ($left->minorUnits - $right->minorUnits))');
    expect($contract->ensures[1]->format())
        ->toBe('($this->subtract($left, $right)->currency === $left->currency)');

    $generated = (new ContractInputGenerator(mappings: $mappings))->generate($contract, seed: 7);
    expect($generated)->not->toBe([]);

    foreach ($generated as $sample) {
        expect($sample['left']['currency'])->toBe($sample['right']['currency']);
        expect($sample['left'])->toHaveKeys(['minorUnits', 'currency']);
        expect($sample['right'])->toHaveKeys(['minorUnits', 'currency']);
    }

    expect(array_unique(array_map(
        static fn(array $sample): string => $sample['left']['currency']->name,
        $generated,
    )))->toContain('USD', 'EUR');

    $result = (new ContractChecker(mappings: $mappings))->check(MoneyCalculator::class, 'subtract', seed: 7);

    expect($result->isSuccessful())->toBeTrue($result->describe());
    expect($result->minimization)->toBeNull();
    expect($result->evidence->kind)->toBe(ContractEvidenceKind::SampledPhpCheck);
    expect($result->evidence->status)->toBe(VerificationOutcomeStatus::Unknown);
    expect($result->evidence->details['checkedSamples'])->toBe($result->inputCount);
    expect($result->evidence->details['discardedSamples'])->toBe(0);
    expect($result->describe())
        ->toContain('Sampled PHP check passed')
        ->toContain('not a proof')
        ->toContain('Seed: 7');
});

it('reports a wrong Money method with minimized readable field input and result', function (): void {
    $mappings = issue63Mappings();
    $result = (new ContractChecker(mappings: $mappings))->check(WrongMoneyCalculator::class, 'subtract', seed: 1);

    expect($result->isSuccessful())->toBeFalse();
    expect($result->evidence->status)->toBe(VerificationOutcomeStatus::Refuted);
    expect($result->evidence->details['failure']['kind'])->toBe('postcondition');
    expect($result->evidence->details['failure']['assignments'])->toBe([
        'left' => ['minorUnits' => 0, 'currency' => Currency::class . '::USD'],
        'right' => ['minorUnits' => 0, 'currency' => Currency::class . '::USD'],
    ]);
    expect($result->evidence->details['failure']['clause'])
        ->toBe('($this->subtract($left, $right)->minorUnits === ($left->minorUnits - $right->minorUnits))');
    expect($result->evidence->details['failure']['clauseLocation'])
        ->toContain(issue63FixtureFile() . ':');
    expect($result->evidence->details['failure']['result'])
        ->toContain(Money::class . '{minorUnits: 1')
        ->toContain(Currency::class . '::USD');
    expect($result->minimization)->toBeInstanceOf(MinimizationResult::class);
    expect($result->describe())
        ->toContain('after shrinking the smallest failing input found')
        ->toContain('"left":{"minorUnits":0')
        ->toContain('"right":{"minorUnits":0')
        ->toContain(Currency::class . '::USD')
        ->toContain('result ' . Money::class . '{minorUnits: 1')
        ->toContain('not a proof');
});

it('shrinks failing value-object inputs field by field and recursively for nested value objects', function (): void {
    $mappings = issue63Mappings();
    $checker = new ContractChecker(mappings: $mappings);
    $money = $checker->check(ShrinkableMoneyCalculator::class, 'subtract', seed: 1);

    expect($money->isSuccessful())->toBeFalse();
    expect($money->evidence->details['failure']['assignments'])->toBe([
        'left' => ['minorUnits' => 51, 'currency' => Currency::class . '::USD'],
        'right' => ['minorUnits' => 0, 'currency' => Currency::class . '::USD'],
    ]);
    expect($money->evidence->details['minimization']['original']['left']['minorUnits'])->toBe(100);
    expect($money->minimization?->improved)->toBeTrue();
    expect($money->describe())
        ->toContain('"left":{"minorUnits":51')
        ->toContain('"right":{"minorUnits":0')
        ->toContain('"minorUnits":100')
        ->toContain('"minorUnits":51');

    $nested = $checker->check(NestedAmountCalculator::class, 'bump', seed: 1);

    expect($nested->isSuccessful())->toBeFalse();
    expect($nested->evidence->details['failure']['assignments'])->toBe([
        'outer' => ['inner' => ['value' => 51]],
    ]);
    expect($nested->evidence->details['failure']['result'])
        ->toContain(OuterAmount::class . '{inner: ' . InnerAmount::class . '{value: 52}}');
    expect($nested->evidence->details['minimization']['original'])->toBe([
        'outer' => ['inner' => ['value' => 100]],
    ]);
    expect($nested->evidence->details['minimization']['minimized'])->toBe([
        'outer' => ['inner' => ['value' => 51]],
    ]);
    expect($nested->describe())
        ->toContain('"outer":{"inner":{"value":51}}')
        ->toContain('"outer":{"inner":{"value":100}}');
});

it('checks enum fields, enum-case conditions and value-object parameters with scalar or enum results', function (): void {
    $mappings = issue63Mappings();
    $checker = new ContractChecker(mappings: $mappings);

    $enumCondition = $checker->check(CurrencyRequiredMoneyCalculator::class, 'swap', seed: 1);
    expect($enumCondition->isSuccessful())->toBeTrue($enumCondition->describe());
    expect($enumCondition->evidence->details['checkedSamples'])->toBeGreaterThan(0);

    $intResult = $checker->check(MoneyInspection::class, 'minorUnits', seed: 1);
    expect($intResult->isSuccessful())->toBeTrue($intResult->describe());

    $enumResult = $checker->check(CurrencyInspection::class, 'currency', seed: 1);
    expect($enumResult->isSuccessful())->toBeTrue($enumResult->describe());

    $factory = $checker->check(MoneyFactory::class, 'mint', seed: 1);
    expect($factory->isSuccessful())->toBeTrue($factory->describe());

    $contract = (new MethodContractDiscovery(mappings: $mappings))->discover(CurrencyInspection::class, 'currency');
    $wrong = $checker->checkContract($contract, fn(Money $money): Currency => Currency::USD, seed: 1);
    expect($wrong->isSuccessful())->toBeFalse();
    expect($wrong->evidence->details['failure']['assignments']['money']['currency'])
        ->toBe(Currency::class . '::EUR');
    expect($wrong->evidence->details['failure']['result'])->toBe(Currency::class . '::USD');
    expect($wrong->describe())->toContain(Currency::class . '::EUR')
        ->toContain(Currency::class . '::USD');
});

it('builds hidden value objects through mapping factories and reads fields through accessor methods', function (): void {
    $mappings = issue63Mappings();
    $mapping = $mappings->mapping(HiddenMoney::class);

    expect($mapping)->not->toBeNull();
    expect($mapping?->factoryMethod)->toBe('of');
    expect($mapping?->field('minorUnits')->accessor)->toBe('amount');
    expect($mapping?->describe())->toContain('accessor amount()')
        ->toContain('via factory ' . HiddenMoney::class . '::of()');

    $semantics = new ValueObjectSemantics($mappings);
    $hidden = HiddenMoney::of(700, Currency::EUR);
    $value = $semantics->fromObject($hidden);
    expect($value->get('minorUnits'))->toBe(700);
    expect($value->get('currency'))->toBe(Currency::EUR);
    expect($semantics->toObject($value))->toEqual($hidden);

    $result = (new ContractChecker(mappings: $mappings))->check(HiddenMoneyLedger::class, 'subtract', seed: 1);
    expect($result->isSuccessful())->toBeTrue($result->describe());
    expect($result->evidence->details['checkedSamples'])->toBeGreaterThan(0);

    $calls = 0;
    $closureMappings = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(HiddenMoney::class)
        ->field('minorUnits', MappedType::integer(), property: 'amount', accessor: 'amount')
        ->field('currency', MappedType::enum(Currency::class), accessor: 'currency')
        ->factory(function (int $amount, Currency $currency) use (&$calls): HiddenMoney {
            $calls++;

            return HiddenMoney::of($amount, $currency);
        })
        ->build($closureMappings);

    $closureResult = (new ContractChecker(mappings: $closureMappings))->check(HiddenMoneyLedger::class, 'subtract', seed: 2);
    expect($closureResult->isSuccessful())->toBeTrue($closureResult->describe());
    expect($calls)->toBeGreaterThan(0);
});

it('discards constructor- and factory-refused value-object inputs, counts them and shows readable entries', function (): void {
    $mappings = issue63Mappings();
    $result = (new ContractChecker(mappings: $mappings))->check(PositiveMoneyAdder::class, 'add', seed: 1);

    expect($result->isSuccessful())->toBeTrue($result->describe());
    expect($result->evidence->details['checkedSamples'])->toBeGreaterThan(0);
    expect($result->evidence->details['discardedSamples'])->toBeGreaterThan(0);
    expect($result->evidence->details['discardedSamples'])
        ->toBe(count($result->evidence->details['discarded']));
    $discarded = $result->evidence->details['discarded'][0];
    expect($discarded['kind'])->toBe('construction');
    expect($discarded['assignments']['left'])->toHaveKeys(['minorUnits', 'currency']);
    expect($discarded['error'])->toContain('minorUnits must be non-negative');
    expect($result->describe())
        ->toContain('Discarded: ' . $result->evidence->details['discardedSamples'])
        ->toContain('Discarded input:')
        ->toContain('constructor/factory for add refused')
        ->toContain('minorUnits must be non-negative');

    $factoryMappings = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(PositiveMoney::class)
        ->integer('minorUnits')
        ->enum('currency', Currency::class)
        ->factory(static function (int $minorUnits, Currency $currency): PositiveMoney {
            if ($minorUnits < 0) {
                throw new RuntimeException('factory refused negative minor units');
            }

            return new PositiveMoney($minorUnits, $currency);
        })
        ->build($factoryMappings);

    $factoryResult = (new ContractChecker(mappings: $factoryMappings))->check(PositiveMoneyAdder::class, 'add', seed: 1);
    expect($factoryResult->isSuccessful())->toBeTrue($factoryResult->describe());
    expect($factoryResult->evidence->details['discardedSamples'])->toBeGreaterThan(0);
    expect($factoryResult->evidence->details['discarded'][0]['error'])
        ->toContain('factory refused negative minor units');
});

it('normalizes user-supplied value-object objects and field arrays through withInputs', function (): void {
    $mappings = issue63Mappings();
    $contract = (new MethodContractDiscovery(mappings: $mappings))->discover(MoneyCalculator::class, 'subtract');
    $checker = new ContractChecker(mappings: $mappings);
    $seen = [];
    $result = $checker->checkContract(
        $contract,
        function (Money $left, Money $right) use (&$seen): Money {
            $seen[] = [$left, $right];

            return new Money($left->minorUnits - $right->minorUnits, $left->currency);
        },
        seed: 5,
        extraInputs: [[
            'left' => ['minorUnits' => 10, 'currency' => Currency::USD],
            'right' => new Money(4, Currency::USD),
        ]],
    );

    expect($result->isSuccessful())->toBeTrue($result->describe());
    expect($result->inputCount)->toBe($result->generatedInputs + 1);
    expect($seen)->toHaveCount($result->inputCount);
    $matched = array_filter(
        $seen,
        static fn(array $pair): bool => $pair[0]->minorUnits === 10 && $pair[1]->minorUnits === 4,
    );
    expect($matched)->toHaveCount(1);
    expect(array_values($matched)[0][0]->currency)->toBe(Currency::USD);

    expect(fn() => $checker->checkContract($contract, fn(Money $l, Money $r): Money => $l, extraInputs: [[
        'left' => ['minorUnits' => 1],
        'right' => ['minorUnits' => 1, 'currency' => Currency::USD],
    ]]))->toThrow(InvalidArgumentException::class, 'missing mapped field currency');

    expect(fn() => $checker->checkContract($contract, fn(Money $l, Money $r): Money => $l, extraInputs: [[
        'left' => ['minorUnits' => 1, 'currency' => 'USD'],
        'right' => ['minorUnits' => 1, 'currency' => Currency::USD],
    ]]))->toThrow(InvalidArgumentException::class, 'strict case identity');
});

it('registers value-object mappings through checker and definition APIs and refuses unmapped types fail-closed', function (): void {
    expect(fn() => (new MethodContractDiscovery())->discover(MoneyCalculator::class, 'subtract'))
        ->toThrow(ParseException::class, 'explicit ValueObjectMapping');

    $mappings = issue63Mappings();
    $checkerFromDiscovery = new ContractChecker(
        discovery: new MethodContractDiscovery(mappings: $mappings),
    );
    $viaDiscovery = $checkerFromDiscovery->check(MoneyCalculator::class, 'subtract', seed: 3);
    expect($viaDiscovery->isSuccessful())->toBeTrue($viaDiscovery->describe());

    $definition = (new ContractCheckDefinition(MoneyCalculator::class, 'subtract'))
        ->mapping(ValueObjectMapping::define(Money::class)
            ->integer('minorUnits')
            ->enum('currency', Currency::class)
            ->build())
        ->seed(4)
        ->withInputs([[
            'left' => ['minorUnits' => 8, 'currency' => Currency::USD],
            'right' => ['minorUnits' => 3, 'currency' => Currency::USD],
        ]]);

    $viaDefinition = $definition->check();
    expect($viaDefinition->isSuccessful())->toBeTrue($viaDefinition->describe());
    expect($viaDefinition->inputCount)->toBe($viaDefinition->generatedInputs + 1);
});

it('discovers equivalent Pest closure contracts over value-object fields with mappings', function (): void {
    ContractRegistry::resetDefault();
    $mappings = issue63Mappings();
    $attribute = (new MethodContractDiscovery(mappings: $mappings))->discover(MoneyCalculator::class, 'subtract');
    $pest = contract(MoneyCalculator::class, 'subtract', mappings: $mappings)
        ->requires(fn($left, $right) => $left->currency === $right->currency
            && -1000 <= $left->minorUnits && $left->minorUnits <= 1000
            && -1000 <= $right->minorUnits && $right->minorUnits <= 1000)
        ->ensures(fn($r, $left, $right) => $r->minorUnits === $left->minorUnits - $right->minorUnits)
        ->ensures(fn($r, $left, $right) => $r->currency === $left->currency)
        ->discover();

    expect($pest->equalsSemantically($attribute))->toBeTrue();
    expect($pest->fingerprint())->toBe($attribute->fingerprint());
    expect($pest->ensures[0]->format())
        ->toBe('($this->subtract($left, $right)->minorUnits === ($left->minorUnits - $right->minorUnits))');

    ContractRegistry::resetDefault();
    $chained = contract(MoneyCalculator::class, 'subtract')
        ->mappings($mappings)
        ->requires(fn($left, $right) => $left->currency === $right->currency
            && -1000 <= $left->minorUnits && $left->minorUnits <= 1000
            && -1000 <= $right->minorUnits && $right->minorUnits <= 1000)
        ->ensures(fn($r, $left, $right) => $r->minorUnits === $left->minorUnits - $right->minorUnits)
        ->ensures(fn($r, $left, $right) => $r->currency === $left->currency)
        ->discover();
    expect($chained->fingerprint())->toBe($attribute->fingerprint());
});

it('keeps extra-call and result field notation working with value objects and shows every call', function (): void {
    $mappings = issue63Mappings();
    $result = (new ContractChecker(mappings: $mappings))->check(OtherCallMoneyCalculator::class, 'subtract', seed: 1);

    expect($result->isSuccessful())->toBeFalse();
    expect($result->evidence->details['failure']['clause'])
        ->toBe('($this->subtract($left, $right)->minorUnits === $this->subtract($right, $left)->minorUnits)');
    $calls = $result->evidence->details['failure']['calls'];
    expect($calls)->toHaveCount(2);
    expect($calls[0]['kind'])->toBe('result');
    expect($calls[0]['call'])->toBe('$this->subtract($left, $right)');
    expect($calls[1]['kind'])->toBe('extra');
    expect($calls[1]['call'])->toBe('$this->subtract($right, $left)');
    expect($calls[0]['result'])->toContain(Money::class . '{minorUnits: -1')
        ->toContain(Currency::class . '::USD');
    expect($calls[1]['result'])->toContain(Money::class . '{minorUnits: 1')
        ->toContain(Currency::class . '::USD');
    expect($result->describe())
        ->toContain('result $this->subtract($left, $right)')
        ->toContain('extra $this->subtract($right, $left)');
});

it('generates repeatable seeded value-object inputs, varies them across seeds and repeats failures', function (): void {
    $mappings = issue63Mappings();
    $contract = (new MethodContractDiscovery(mappings: $mappings))->discover(MoneyCalculator::class, 'subtract');
    $generator = new ContractInputGenerator(mappings: $mappings);

    $first = $generator->generate($contract, seed: 42);
    $second = $generator->generate($contract, seed: 42);
    $different = $generator->generate($contract, seed: 43);

    expect($first)->toBe($second);
    expect($first)->not->toBe($different);
    expect($first)->not->toBe([]);

    $checker = new ContractChecker(mappings: $mappings);
    $failureA = $checker->check(WrongMoneyCalculator::class, 'subtract', seed: 123);
    $failureB = $checker->check(WrongMoneyCalculator::class, 'subtract', seed: 123);

    expect($failureA->evidence->details['seed'])->toBe(123);
    expect($failureA->evidence->details['failure'])->toBe($failureB->evidence->details['failure']);
    expect($failureA->describe())->toContain('seed=123')->toContain('Seed: 123');
});

it('supports constant multiplication in parser, semantics, domain resolver, Lean generation and checkContract', function (): void {
    $contract = (new MethodContractDiscovery())->discover(PercentageFee::class, 'fee');
    expect($contract->ensures[0]->format())->toBe('(($this->fee($x) * 100) <= ($x * 5))');

    $semantics = new DeclaredSemantics();
    $expression = $contract->ensures[0]->expression;
    expect($semantics->evaluate($expression, [
        'x' => 100,
        ResultExpression::ASSIGNMENT_KEY => 5,
    ]))->toBeTrue();
    expect($semantics->evaluate($expression, [
        'x' => 100,
        ResultExpression::ASSIGNMENT_KEY => 6,
    ]))->toBeFalse();

    $nonLiteral = new BinaryExpression(
        BinaryOperator::Multiply,
        new VariableReference('x', ExpressionType::Integer),
        new VariableReference('x', ExpressionType::Integer),
    );
    expect(fn() => $semantics->evaluate($nonLiteral, ['x' => 3]))
        ->toThrow(InvalidArgumentException::class, 'integer literal constant');

    expect(fn() => (new MethodContractDiscovery())->discover(NonLiteralMultiplicationContract::class, 'product'))
        ->toThrow(ParseException::class, 'integer literal constant');

    $mappings = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(\PestFormalFixture\Domain\Money::class)
        ->integer('minorUnits')
        ->enum('currency', \PestFormalFixture\Domain\Currency::class)
        ->build($mappings);
    $resolver = new DomainContractResolver($mappings);
    $valid = $resolver->validateMethod(PercentageMoneyContract::class, 'subtract');
    expect($valid->isValid())->toBeTrue($valid->describe());
    $invalid = $resolver->validateMethod(NonConstantMultiplicationContract::class, 'product');
    expect($invalid->isValid())->toBeFalse();
    expect($invalid->diagnostics[0]->code)->toBe('unsupported_operator');
    expect($invalid->diagnostics[0]->message)->toContain('integer literal constant');

    $property = (new PropertyParser())->parse(
        'literal multiplication property',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => 0 <= $x,
        fn($x) => $x * 5 <= $x * 100,
    );
    $generated = (new LeanObligationGenerator())->generate($property);
    expect($generated->proposition)->toContain('*');
    expect($generated->source)->toContain('*');

    $checker = new ContractChecker();
    $passing = $checker->check(PercentageFee::class, 'fee', seed: 1);
    expect($passing->isSuccessful())->toBeTrue($passing->describe());

    $failing = $checker->check(WrongPercentageFee::class, 'fee', seed: 1);
    expect($failing->isSuccessful())->toBeFalse();
    expect($failing->evidence->details['failure']['clause'])->toBe('(($this->fee($x) * 100) <= ($x * 5))');
    expect($failing->evidence->details['failure']['assignments'])->toBe(['x' => 1]);
});

it('refuses value-object modelProof fail-closed and validates mapping accessor/factory errors', function (): void {
    $mappings = issue63Mappings();
    $contract = (new MethodContractDiscovery(mappings: $mappings))->discover(MoneyCalculator::class, 'subtract');
    $property = (new PropertyParser())->parse(
        'dummy property',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => true,
        fn($x) => true,
    );
    $failed = new VerificationResult(
        status: VerificationStatus::ProofFailed,
        module: 'GeneratedObligation',
        declaration: 'PestFormalGenerated.obligation_failed',
        message: 'not proved',
    );
    $evidence = (new ContractEvidenceReporter(mappings: $mappings))->modelProof($contract, $property, $failed);
    expect($evidence->kind)->toBe(ContractEvidenceKind::ModelProof);
    expect($evidence->status)->toBe(VerificationOutcomeStatus::Unsupported);
    expect($evidence->isSuccessful())->toBeFalse();
    expect($evidence->details['reason'])->toBe('unsupported_value_object_in_condition');
    expect($evidence->details['translatable'])->toBeFalse();
    expect($evidence->summary)->toContain('no translation to Lean')
        ->toContain('checkContract');

    expect(fn() => ValueObjectMapping::define(HiddenMoney::class)
        ->field('minorUnits', MappedType::integer(), property: 'amount', accessor: 'missing')
        ->field('currency', MappedType::enum(Currency::class), accessor: 'currency')
        ->factory('of')
        ->build())->toThrow(DomainDefinitionException::class, 'unknown accessor method missing');

    expect(fn() => ValueObjectMapping::define(HiddenMoney::class)
        ->field('minorUnits', MappedType::integer(), property: 'amount', accessor: 'currency')
        ->field('currency', MappedType::enum(Currency::class), accessor: 'currency')
        ->factory('of')
        ->build())->toThrow(DomainDefinitionException::class, 'must declare return type');

    expect(fn() => ValueObjectMapping::define(HiddenMoney::class)
        ->field('minorUnits', MappedType::integer(), property: 'amount', accessor: 'amount')
        ->field('currency', MappedType::enum(Currency::class), accessor: 'currency')
        ->factory('missing')
        ->build())->toThrow(DomainDefinitionException::class, 'unknown factory method missing');

    expect(fn() => ValueObjectMapping::define(HiddenMoney::class)
        ->field('minorUnits', MappedType::integer(), property: 'amount', accessor: 'amount')
        ->field('currency', MappedType::enum(Currency::class), accessor: 'currency')
        ->factory(static fn(int $amount): HiddenMoney => HiddenMoney::of($amount, Currency::USD))
        ->build())->toThrow(DomainDefinitionException::class, 'must accept exactly 2');
});

it('proves literal multiplication soundly through Lean omega', function (): void {
    $property = (new PropertyParser())->parse(
        'literal multiplication omega support',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => 0 <= $x && $x <= 100,
        fn($x) => $x * 5 <= $x * 100,
    );
    $verifier = new \Pest\Formal\Property\PropertyVerifier();
    $result = $verifier->verify($property, temporaryBaseDirectory: Tools::buildDirectory('issue63-multiply-lean'));

    expect($result->isVerified())->toBeTrue($result->describe());
})->group('lean');
