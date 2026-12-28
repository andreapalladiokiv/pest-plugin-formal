<?php

declare(strict_types=1);

use Pest\Formal\Contract\ClassInvariantDiscovery;
use Pest\Formal\Contract\ContractChecker;
use Pest\Formal\Contract\ContractInputGenerator;
use Pest\Formal\Contract\Invariant;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Domain\Contract\DomainContractResolver;
use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Expression\ThisExpression;
use Pest\Formal\Tests\Support\Tools;
use PestFormalFixture\Issue66\Discount;
use PestFormalFixture\Issue66\CorrectDiscount;
use PestFormalFixture\Issue66\ChildInvariant;
use PestFormalFixture\Issue66\ExplicitMappedDiscount;
use PestFormalFixture\Issue66\InnerRange;
use PestFormalFixture\Issue66\InvalidInvariantCall;
use PestFormalFixture\Issue66\InvalidInvariantConstantType;
use PestFormalFixture\Issue66\InvalidInvariantField;
use PestFormalFixture\Issue66\InvalidInvariantFieldType;
use PestFormalFixture\Issue66\InvalidInvariantNonBoolean;
use PestFormalFixture\Issue66\InvalidInvariantParameter;
use PestFormalFixture\Issue66\InvariantOnEnum;
use PestFormalFixture\Issue66\InvariantOnInterface;
use PestFormalFixture\Issue66\ManualConstructorAcceptsInvalid;
use PestFormalFixture\Issue66\ManualConstructorDiscount;
use PestFormalFixture\Issue66\MutableCounter;
use PestFormalFixture\Issue66\NarrowConstructorDiscount;
use PestFormalFixture\Issue66\OuterRangeConsumer;
use PestFormalFixture\Issue66\RangeEcho;
use PestFormalFixture\Issue66\RepeatedInvariant;
use PestFormalFixture\Issue66\ReturnedBox;
use PestFormalFixture\Issue66\TraitInvariantUser;
use PestFormalFixture\Issue66\UnsatisfiableInvariant;
use PestFormalFixture\Issue66\ValidInvariant;
use PestFormalFixture\Issue66\WiderConstructorDiscount;
use PestFormalFixture\Issue66\ErrorConstructorDiscount;
use PestFormalFixture\Issue66\ConstructorEnsuresOwner;
use PestFormalFixture\Issue66\ConstructorEnsuresWrong;
use PestFormalFixture\Issue66\ConstructorCallsItself;

require_once __DIR__ . '/../../fixtures/contracts/Issue66InvariantContracts.php';
require_once __DIR__ . '/../../fixtures/domain/Issue66Valid.php';
require_once __DIR__ . '/../../fixtures/domain/Issue66Invalid.php';

function issue66FixtureFile(): string
{
    return realpath(__DIR__ . '/../../fixtures/contracts/Issue66InvariantContracts.php')
        ?: __DIR__ . '/../../fixtures/contracts/Issue66InvariantContracts.php';
}

it('declares Invariant as a repeatable class attribute and refuses unsupported placements', function (): void {
    $reflection = new ReflectionClass(Invariant::class);
    $attributes = $reflection->getAttributes(Attribute::class);

    expect($attributes)->toHaveCount(1);
    $flags = $attributes[0]->newInstance()->flags;
    expect($flags & Attribute::TARGET_CLASS)->toBe(Attribute::TARGET_CLASS);
    expect($flags & Attribute::IS_REPEATABLE)->toBe(Attribute::IS_REPEATABLE);

    try {
        (new ClassInvariantDiscovery())->discover(InvariantOnEnum::class);
        $this->fail('Expected enum invariant refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())
            ->toContain('Invariant attribute cannot be used on enum')
            ->toContain(InvariantOnEnum::class);
        expect($exception->span?->file)->toBe(issue66FixtureFile());
        expect($exception->span?->startLine)->toBeGreaterThan(0);
    }

    try {
        (new ClassInvariantDiscovery())->discover(InvariantOnInterface::class);
        $this->fail('Expected interface invariant refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())
            ->toContain('Invariant attribute cannot be used on interface')
            ->toContain(InvariantOnInterface::class);
    }

    try {
        (new ClassInvariantDiscovery())->discover(InvalidInvariantCall::class);
        $this->fail('Expected method call invariant refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())
            ->toContain('Contract Invariant cannot call')
            ->toContain('method calls are not allowed in invariant conditions');
    }

    try {
        (new ClassInvariantDiscovery())->discover(InvalidInvariantParameter::class);
        $this->fail('Expected parameter invariant refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())
            ->toContain('Unknown variable $x')
            ->toContain('an invariant has no parameters');
    }
});

it('discovers repeatable, inherited, trait and private-field invariants with source spans', function (): void {
    $repeatable = (new ClassInvariantDiscovery())->discover(RepeatedInvariant::class);
    expect($repeatable)->toHaveCount(2);
    expect($repeatable[0]->format())->toBe('(0 <= $this->value)');
    expect($repeatable[1]->format())->toBe('($this->value <= 5)');
    expect($repeatable[0]->declaringClass)->toBe(RepeatedInvariant::class);
    expect($repeatable[0]->span->file)->toBe(issue66FixtureFile());
    expect($repeatable[0]->toArray())->toHaveKeys(['declaringClass', 'expression', 'canonical', 'location']);

    $child = (new ClassInvariantDiscovery())->discover(ChildInvariant::class);
    expect(array_map(static fn($invariant) => $invariant->declaringClass, $child))
        ->toContain(ChildInvariant::class)
        ->toContain(PestFormalFixture\Issue66\BaseInvariant::class);
    $joined = implode("\n", array_map(static fn($invariant) => $invariant->format(), $child));
    expect($joined)
        ->toContain('$this->base >= 0')
        ->toContain('$this->child <= 5');

    $trait = (new ClassInvariantDiscovery())->discover(TraitInvariantUser::class);
    $joined = implode("\n", array_map(static fn($invariant) => $invariant->format(), $trait));
    expect($joined)
        ->toContain('$this->amount >= 0')
        ->toContain('$this->amount <= 100');
    expect(array_map(static fn($invariant) => $invariant->declaringClass, $trait))
        ->toContain(PestFormalFixture\Issue66\PositiveTrait::class)
        ->toContain(TraitInvariantUser::class);
});

it('generates receiver, parameter and nested objects satisfying invariants with boundaries tried', function (): void {
    $contract = (new MethodContractDiscovery())->discover(Discount::class, 'value');
    expect($contract->invariants)->toHaveCount(1);
    expect($contract->invariants[0]->format())->toBe('((0 <= $this->percent) && ($this->percent <= 100))');

    $inputs = (new ContractInputGenerator())->generate($contract, seed: 4);
    $values = array_map(static fn(array $sample): int => $sample[ThisExpression::ASSIGNMENT_KEY]['percent'], $inputs);
    expect($values)->toContain(0, 1, 100, 99);
    expect(array_filter($values, static fn(int $value): bool => $value < 0 || $value > 100))->toBe([]);

    foreach (range(0, 19) as $seed) {
        $result = (new ContractChecker())->check(Discount::class, 'value', seed: $seed);
        expect($result->isSuccessful())->toBeFalse("seed {$seed}");
    }

    foreach (range(0, 4) as $seed) {
        $correct = (new ContractChecker())->check(CorrectDiscount::class, 'value', seed: $seed);
        expect($correct->isSuccessful())->toBeTrue($correct->describe());
    }

    $mappings = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(InnerRange::class)->integer('value')->build($mappings);
    $checker = new ContractChecker(mappings: $mappings);
    $rangeContract = (new MethodContractDiscovery(mappings: $mappings))->discover(RangeEcho::class, 'echoRange');
    $rangeInputs = (new ContractInputGenerator(mappings: $mappings))->generate($rangeContract, seed: 2);
    $parameterValues = array_map(static fn(array $sample): int => $sample['value']['value'], $rangeInputs);
    expect($parameterValues)->toContain(0, 1);
    expect(array_filter($parameterValues, static fn(int $value): bool => $value < 0))->toBe([]);
    expect($checker->check(RangeEcho::class, 'echoRange', seed: 2)->isSuccessful())->toBeTrue();

    ValueObjectMapping::define(\PestFormalFixture\Issue66\OuterRange::class)
        ->valueObject('inner', InnerRange::class)
        ->build($mappings);
    $outerContract = (new MethodContractDiscovery(mappings: $mappings))->discover(OuterRangeConsumer::class, 'echoOuter');
    $outerInputs = (new ContractInputGenerator(mappings: $mappings))->generate($outerContract, seed: 3);
    $nestedValues = array_map(static fn(array $sample): int => $sample['outer']['inner']['value'], $outerInputs);
    expect($nestedValues)->toContain(0, 1);
    expect(array_filter($nestedValues, static fn(int $value): bool => $value < 0))->toBe([]);
    expect($checker->check(OuterRangeConsumer::class, 'echoOuter', seed: 3)->isSuccessful())->toBeTrue();

    $repeated = (new MethodContractDiscovery())->discover(RepeatedInvariant::class, 'read');
    $repeatedInputs = (new ContractInputGenerator())->generate($repeated, seed: 1);
    $repeatedValues = array_map(static fn(array $sample): int => $sample[ThisExpression::ASSIGNMENT_KEY]['value'], $repeatedInputs);
    expect($repeatedValues)->toContain(0, 5, 1, 4);
    expect(array_filter($repeatedValues, static fn(int $value): bool => $value < 0 || $value > 5))->toBe([]);
});

it('checks returned object invariants and mutable receiver invariants after the call', function (): void {
    $returned = (new ContractChecker())->check(ReturnedBox::class, 'box', seed: 0);
    expect($returned->isSuccessful())->toBeFalse();
    expect($returned->evidence->details['failure']['kind'])->toBe('invariant');
    expect($returned->evidence->details['failure']['phase'])->toBe('result');
    expect($returned->evidence->summary)->toContain('returned object violates invariant');

    $mutable = (new ContractChecker())->check(MutableCounter::class, 'corrupt', seed: 0);
    expect($mutable->isSuccessful())->toBeFalse();
    expect($mutable->evidence->details['failure']['kind'])->toBe('invariant');
    expect($mutable->evidence->details['failure']['phase'])->toBe('receiver_after_call');
    expect($mutable->evidence->summary)->toContain('receiver violates invariant after the call');

    $child = (new ContractChecker())->check(ChildInvariant::class, 'sum', seed: 0);
    expect($child->isSuccessful())->toBeTrue($child->describe());

    $trait = (new ContractChecker())->check(TraitInvariantUser::class, 'double', seed: 0);
    expect($trait->isSuccessful())->toBeTrue($trait->describe());
});

it('checks constructors against invariants with known mapping and bounds', function (): void {
    $checker = new ContractChecker();

    $discount = $checker->check(Discount::class, '__construct', seed: 0);
    expect($discount->isSuccessful())->toBeTrue($discount->describe());
    expect($discount->evidence->details['invariantMapping']['known'])->toBeTrue();

    $narrow = $checker->check(NarrowConstructorDiscount::class, '__construct', seed: 0);
    expect($narrow->isSuccessful())->toBeFalse();
    expect($narrow->evidence->details['failure']['kind'])->toBe('invariant');
    expect($narrow->evidence->details['failure']['phase'])->toBe('constructor_should_accept');
    expect($narrow->evidence->details['failure']['problem'])->toContain('refused arguments that satisfy invariant');
    expect($narrow->evidence->details['failure']['assignments'])->toBe(['percent' => 100]);

    $wider = $checker->check(WiderConstructorDiscount::class, '__construct', seed: 0);
    expect($wider->isSuccessful())->toBeFalse();
    expect($wider->evidence->details['failure']['kind'])->toBe('invariant');
    expect($wider->evidence->details['failure']['phase'])->toBe('constructor_should_refuse');
    expect($wider->evidence->details['failure']['problem'])->toContain('accepted arguments that violate invariant');

    $error = $checker->check(ErrorConstructorDiscount::class, '__construct', seed: 0);
    expect($error->isSuccessful())->toBeFalse();
    expect($error->evidence->details['failure']['kind'])->toBe('php_error');
    expect($error->evidence->details['failure']['error'])->toContain('Error: broken constructor error');

    $manuals = $checker->check(ManualConstructorDiscount::class, '__construct', seed: 0);
    expect($manuals->isSuccessful())->toBeTrue($manuals->describe());
    expect($manuals->evidence->details['invariantMapping']['known'])->toBeFalse();
    expect($manuals->describe())->toContain('Parameter-to-field mapping')
        ->toContain('unknown')
        ->toContain('only objects that were built');

    $invalidManual = $checker->check(ManualConstructorAcceptsInvalid::class, '__construct', seed: 0);
    expect($invalidManual->isSuccessful())->toBeFalse();
    expect($invalidManual->evidence->details['failure']['kind'])->toBe('invariant');
    expect($invalidManual->evidence->summary)->toContain('built object violates invariant');

    $mappings = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(ExplicitMappedDiscount::class)
        ->integer('percent')
        ->build($mappings);
    $explicit = (new ContractChecker(mappings: $mappings))->check(ExplicitMappedDiscount::class, '__construct', seed: 0);
    expect($explicit->isSuccessful())->toBeTrue($explicit->describe());
    expect($explicit->evidence->details['invariantMapping']['known'])->toBeTrue();

    $unsatisfiable = $checker->check(UnsatisfiableInvariant::class, '__construct', seed: 0);
    expect($unsatisfiable->isSuccessful())->toBeFalse();
    expect($unsatisfiable->evidence->details['failure']['kind'])->toBe('invariant');

    $unsatisfiableMethod = $checker->check(UnsatisfiableInvariant::class, 'read', seed: 0);
    expect($unsatisfiableMethod->isSuccessful())->toBeFalse();
});

it('checks constructor Ensures reading fields and refuses constructor calls in conditions', function (): void {
    $checker = new ContractChecker();

    $owner = $checker->check(ConstructorEnsuresOwner::class, '__construct', seed: 0);
    expect($owner->isSuccessful())->toBeTrue($owner->describe());

    $wrong = $checker->check(ConstructorEnsuresWrong::class, '__construct', seed: 0);
    expect($wrong->isSuccessful())->toBeFalse();
    expect($wrong->evidence->details['failure']['kind'])->toBe('postcondition');
    expect($wrong->evidence->details['failure']['clause'])->toBe('($this->percent === ($percent + 1))');

    try {
        (new MethodContractDiscovery())->discover(ConstructorCallsItself::class, '__construct');
        $this->fail('Expected constructor call refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())
            ->toContain('Contract Ensures for constructor __construct cannot call')
            ->toContain('a constructor has no result value');
    }
});

it('validates invariant names, types and source spans in domain validation and PHPStan', function (): void {
    $resolver = new DomainContractResolver();

    expect($resolver->validateInvariants(ValidInvariant::class)->isValid())->toBeTrue();
    expect($resolver->validateMethod(ValidInvariant::class, 'read')->isValid())->toBeTrue();

    $invalid = [
        [InvalidInvariantField::class, 'unknown_field', 'Unknown field missing'],
        [InvalidInvariantFieldType::class, 'unsupported_field_type', 'unsupported type'],
        [InvalidInvariantCall::class, 'unsupported_call', 'method calls are not allowed in invariant'],
        [InvalidInvariantParameter::class, 'unknown_variable', 'invariant has no parameters'],
        [InvalidInvariantNonBoolean::class, 'non_boolean_clause', 'Boolean expression'],
        [InvalidInvariantConstantType::class, 'unsupported_constant_type', 'InvalidInvariantConstantType::NAME'],
        [InvariantOnEnum::class, 'invariant_on_enum', 'cannot be used on enum'],
    ];

    foreach ($invalid as [$class, $code, $needle]) {
        $report = $resolver->validateInvariants($class);
        expect($report->isValid())->toBeFalse($class);
        expect($report->diagnostics[0]->code)->toBe($code, $class);
        expect($report->diagnostics[0]->message)->toContain($needle);
        expect($report->diagnostics[0]->span->file)->toContain('Issue66');
    }

    $interfaceReport = $resolver->validateInvariants(InvariantOnInterface::class);
    expect($interfaceReport->diagnostics[0]->code)->toBe('invariant_on_interface');

    $methodReport = $resolver->validateMethod(InvalidInvariantCall::class, 'value');
    expect($methodReport->isValid())->toBeFalse();
    expect(implode("\n", array_map(static fn($diagnostic) => $diagnostic->message, $methodReport->diagnostics)))
        ->toContain('method calls are not allowed in invariant');

    expect($resolver->validateMethod(ConstructorCallsItself::class, '__construct')->diagnostics[0]->code)
        ->toBe('unsupported_call');

    $valid = issue66Phpstan('phpstan-issue66-valid.neon');
    expect($valid['exit'])->toBe(0, $valid['output']);
    expect($valid['json']['totals']['file_errors'])->toBe(0);

    $bad = issue66Phpstan('phpstan-issue66-invalid.neon');
    expect($bad['exit'])->toBe(1, $bad['output']);
    expect($bad['json']['totals']['file_errors'])->toBeGreaterThanOrEqual(8);
    $messages = $bad['json']['files'][Tools::root() . '/fixtures/domain/Issue66Invalid.php']['messages'] ?? [];
    $joined = implode("\n", array_map(static fn(array $message): string => $message['message'], $messages));
    expect($joined)->toContain('Unknown field missing')
        ->toContain('method calls are not allowed in invariant conditions')
        ->toContain('an invariant has no parameters')
        ->toContain('BadConstant::NAME')
        ->toContain('cannot be used on enum')
        ->toContain('cannot be used on interface')
        ->toContain('constructor __construct cannot call')
        ->toContain('$this is not available in Requires of constructor');
});

/**
 * @return array<string, mixed>
 */
function issue66Phpstan(string $config): array
{
    $fixtureDirectory = Tools::root() . '/fixtures/domain';
    $process = Tools::run([
        PHP_BINARY,
        Tools::root() . '/vendor/bin/phpstan',
        'analyse',
        '-c',
        $config,
        '--no-progress',
        '--error-format=json',
    ], $fixtureDirectory, 180);
    $decoded = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    return [
        'exit' => $process->getExitCode(),
        'json' => $decoded,
        'output' => $process->getOutput() . $process->getErrorOutput(),
    ];
}
