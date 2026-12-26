<?php

declare(strict_types=1);

use Pest\Formal\Contract\ContractCheckDefinition;
use Pest\Formal\Contract\ContractChecker;
use Pest\Formal\Contract\ContractInputGenerator;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Domain\Contract\DomainContractResolver;
use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\ThisExpression;
use PestFormalFixture\Issue67\BoundedConstructor;
use PestFormalFixture\Issue67\BoundedReceiver;
use PestFormalFixture\Issue67\BrokenConstructorRequires;
use PestFormalFixture\Issue67\ConstructorCallsItself;
use PestFormalFixture\Issue67\ConstructorEnsuresNonReadonly;
use PestFormalFixture\Issue67\ConstructorEnsuresWrong;
use PestFormalFixture\Issue67\ConstructorRequiresUsesThis;
use PestFormalFixture\Issue67\ConstructorRequiresWithInvariant;
use PestFormalFixture\Issue67\FactoryBuilt;
use PestFormalFixture\Issue67\Interval;
use PestFormalFixture\Issue67\Length;
use PestFormalFixture\Issue67\RequiresConstructorReceiver;

require_once __DIR__ . '/../../fixtures/contracts/Issue67ConstructorContracts.php';

it('discovers constructors with Requires, Ensures and constructor restrictions', function (): void {
    $interval = (new MethodContractDiscovery())->discover(Interval::class, '__construct');
    expect($interval->isConstructor)->toBeTrue();
    expect($interval->requires[0]->format())->toBe('($from <= $to)');
    expect($interval->ensures)->toBe([]);
    expect($interval->result->type)->toBe(ExpressionType::ValueObject);
    expect($interval->result->valueObjectClass)->toBe(Interval::class);

    $owner = (new MethodContractDiscovery())->discover(ConstructorEnsuresNonReadonly::class, '__construct');
    expect($owner->isConstructor)->toBeTrue();
    expect($owner->ensures[0]->format())->toBe('($this->limit === $x)');

    try {
        (new MethodContractDiscovery())->discover(ConstructorCallsItself::class, '__construct');
        $this->fail('Expected constructor self-call refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())
            ->toContain('Contract Ensures for constructor __construct cannot call')
            ->toContain('a constructor has no result value');
    }

    try {
        (new MethodContractDiscovery())->discover(ConstructorRequiresUsesThis::class, '__construct');
        $this->fail('Expected constructor Requires $this refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())
            ->toContain('$this is not available in Requires of constructor')
            ->toContain('condition on the arguments');
    }

    $resolver = new DomainContractResolver();
    expect($resolver->validateMethod(Interval::class, '__construct')->isValid())->toBeTrue();
    expect($resolver->validateMethod(ConstructorEnsuresNonReadonly::class, '__construct')->isValid())->toBeTrue();
    expect($resolver->validateMethod(ConstructorCallsItself::class, '__construct')->diagnostics[0]->code)
        ->toBe('unsupported_call');
    expect($resolver->validateMethod(ConstructorRequiresUsesThis::class, '__construct')->diagnostics[0]->code)
        ->toBe('constructor_requires_receiver');
});

it('checks constructors through checkContract with Requires and bounds tried', function (): void {
    $checker = new ContractChecker();
    $interval = $checker->check(Interval::class, '__construct', seed: 0);
    expect($interval->isSuccessful())->toBeTrue($interval->describe());
    expect($interval->evidence->details['failure'] ?? null)->toBeNull();

    $inputs = (new ContractInputGenerator())->generate(
        (new MethodContractDiscovery())->discover(Interval::class, '__construct'),
        seed: 2,
    );
    expect($inputs)->not->toBe([]);
    foreach ($inputs as $input) {
        expect($input['from'])->toBeLessThanOrEqual($input['to']);
    }

    $bounded = $checker->check(BoundedConstructor::class, '__construct', seed: 0);
    expect($bounded->isSuccessful())->toBeTrue($bounded->describe());
    expect($bounded->evidence->details['checkedSamples'])->toBe(11);
    $boundedInputs = (new ContractInputGenerator())->generate(
        (new MethodContractDiscovery())->discover(BoundedConstructor::class, '__construct'),
        seed: 0,
    );
    expect(array_column($boundedInputs, 'x'))->toContain(0, 1, 9, 10);

    $viaDefinition = (new ContractCheckDefinition(BoundedConstructor::class, '__construct'))
        ->seed(1)
        ->withInputs([['x' => 5], ['x' => 6]])
        ->check();
    expect($viaDefinition->isSuccessful())->toBeTrue($viaDefinition->describe());
    expect($viaDefinition->inputCount)->toBe($viaDefinition->generatedInputs + 2);

    $broken = $checker->check(BrokenConstructorRequires::class, '__construct', seed: 0);
    expect($broken->isSuccessful())->toBeFalse();
    expect($broken->evidence->details['failure']['error'])->toContain('always refuses valid');
});

it('builds receiver, parameter and nested objects obeying constructor Requires bounds and literals', function (): void {
    $bounded = (new ContractInputGenerator())->generate(
        (new MethodContractDiscovery())->discover(BoundedReceiver::class, 'read'),
        seed: 0,
    );
    $values = array_map(static fn(array $sample): int => $sample[ThisExpression::ASSIGNMENT_KEY]['x'], $bounded);
    expect($values)->toContain(10, 11, 19, 20);
    expect(array_filter($values, static fn(int $value): bool => $value < 10 || $value > 20))->toBe([]);

    $result = (new ContractChecker())->check(BoundedReceiver::class, 'read', seed: 0);
    expect($result->isSuccessful())->toBeTrue($result->describe());

    $intervalInputs = (new ContractInputGenerator())->generate(
        (new MethodContractDiscovery())->discover(RequiresConstructorReceiver::class, 'span'),
        seed: 0,
    );
    expect($intervalInputs)->not->toBe([]);
    foreach ($intervalInputs as $input) {
        expect($input[ThisExpression::ASSIGNMENT_KEY]['from'])
            ->toBeLessThanOrEqual($input[ThisExpression::ASSIGNMENT_KEY]['to']);
    }
    expect((new ContractChecker())->check(RequiresConstructorReceiver::class, 'span', seed: 0)->isSuccessful())
        ->toBeTrue();
});

it('checks constructor invariants together with constructor Requires and notes bypassed factory attributes', function (): void {
    $checker = new ContractChecker();

    $combined = $checker->check(ConstructorRequiresWithInvariant::class, '__construct', seed: 0);
    expect($combined->isSuccessful())->toBeTrue($combined->describe());

    $ensures = $checker->check(ConstructorEnsuresNonReadonly::class, '__construct', seed: 0);
    expect($ensures->isSuccessful())->toBeTrue($ensures->describe());

    $wrong = $checker->check(ConstructorEnsuresWrong::class, '__construct', seed: 0);
    expect($wrong->isSuccessful())->toBeFalse();
    expect($wrong->evidence->details['failure']['kind'])->toBe('postcondition');

    $length = $checker->check(Length::class, '__construct', seed: 0);
    expect($length->isSuccessful())->toBeTrue($length->describe());
    expect($length->describe())->toContain('Parameter-to-field mapping')
        ->toContain('only objects that were built');

    $mappings = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(FactoryBuilt::class)
        ->integer('amount')
        ->factory(static fn(int $amount): FactoryBuilt => new FactoryBuilt($amount))
        ->build($mappings);
    $factory = (new ContractChecker(mappings: $mappings))->check(FactoryBuilt::class, 'read', seed: 0);
    expect($factory->isSuccessful())->toBeTrue($factory->describe());
    expect($factory->evidence->details['notes'])->toHaveCount(1);
    expect($factory->evidence->details['notes'][0])
        ->toContain('Constructor attributes')
        ->toContain('factory')
        ->toContain('not applied');
    expect($factory->describe())
        ->toContain('Note: Constructor attributes')
        ->toContain('mapping factory');
});
