<?php

declare(strict_types=1);

use Pest\Formal\Contract\ContractClause;
use Pest\Formal\Contract\ContractClauseKind;
use Pest\Formal\Contract\ContractChecker;
use Pest\Formal\Contract\ContractInputGenerator;
use Pest\Formal\Contract\ContractRegistry;
use Pest\Formal\Contract\MethodContract;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Domain\Contract\DomainContractResolver;
use Pest\Formal\Domain\MappedType;
use Pest\Formal\Domain\ValueObjectMapping;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BinaryOperator;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\FieldAccessExpression;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\ThisExpression;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Report\ContractEvidenceKind;
use Pest\Formal\Report\ContractEvidenceReporter;
use Pest\Formal\Semantics\DeclaredSemantics;
use Pest\Formal\Source\MethodSource;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Verification\VerificationResult;
use Pest\Formal\Verification\VerificationStatus;
use PestFormalFixture\Domain\Issue64 as ValidDomain;
use PestFormalFixture\Domain\Issue64Invalid as InvalidDomain;
use PestFormalFixture\Issue64\Amount;
use PestFormalFixture\Issue64\ConstantCases;
use PestFormalFixture\Issue64\FinalConstantLimits;
use PestFormalFixture\Issue64\FinalLimits;
use PestFormalFixture\Issue64\HiddenBox;
use PestFormalFixture\Issue64\Limits;
use PestFormalFixture\Issue64\LooseLimits;
use PestFormalFixture\Issue64\MappedAmount;
use PestFormalFixture\Issue64\MappedBox;
use PestFormalFixture\Issue64\MutableAccount;
use PestFormalFixture\Issue64\OrderState;
use PestFormalFixture\Issue64\PositiveBox;
use PestFormalFixture\Issue64\StaticUsesThis;
use PestFormalFixture\Issue64\TraitUser;

use function Pest\Formal\contract;

require_once __DIR__ . '/../../fixtures/contracts/Issue64ReceiverContracts.php';
require_once __DIR__ . '/../../fixtures/domain/Issue64Valid.php';
require_once __DIR__ . '/../../fixtures/domain/Issue64Invalid.php';

beforeEach(function (): void {
    ContractRegistry::resetDefault();
});

function issue64ContractFile(): string
{
    return realpath(__DIR__ . '/../../fixtures/contracts/Issue64ReceiverContracts.php')
        ?: __DIR__ . '/../../fixtures/contracts/Issue64ReceiverContracts.php';
}

it('reads mapped and private receiver fields in Requires and Ensures and resolves self constants', function (): void {
    $contract = (new MethodContractDiscovery())->discover(Limits::class, 'withTolerance');

    expect($contract->requires[0]->format())
        ->toBe('((((($this->used <= 100) && true) && (\PestFormalFixture\Issue64\Currency::USD === \PestFormalFixture\Issue64\Currency::USD)) && (0 <= $percent)) && ($percent <= 10))');
    expect($contract->requires[0]->expression->type())->toBe(ExpressionType::Boolean);
    expect($contract->ensures[0]->format())
        ->toBe('($this->withTolerance($percent)->amount === $this->amount)');
    expect($contract->result->type)->toBe(ExpressionType::ValueObject);
    expect($contract->result->valueObjectClass)->toBe(Limits::class);

    $result = (new ContractChecker())->check(Limits::class, 'withTolerance', seed: 3);
    expect($result->isSuccessful())->toBeTrue($result->describe());
    expect($result->evidence->details['checkedSamples'])->toBeGreaterThan(0);

    $requiresOnlyNonReadonly = (new MethodContractDiscovery())->discover(MutableAccount::class, 'balance');
    expect($requiresOnlyNonReadonly->requires[0]->format())->toBe('($this->balance >= 0)');
});

it('refuses non-readonly receiver fields in Ensures at discovery, domain validation, runtime and PHPStan', function (): void {
    try {
        (new MethodContractDiscovery())->discover(MutableAccount::class, 'deposit');
        $this->fail('Expected a non-readonly refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())->toContain('Non-readonly field $this->balance')
            ->toContain('Ensures')
            ->toContain('ambiguous')
            ->toContain('Remember() (Later)')
            ->toContain(issue64ContractFile() . ':');
        expect($exception->span?->file)->toBe(issue64ContractFile());
    }

    $domainReport = (new DomainContractResolver())->validateMethod(InvalidDomain\MutableBalance::class, 'reset');
    expect($domainReport->isValid())->toBeFalse();
    expect($domainReport->diagnostics)->toHaveCount(1);
    expect($domainReport->diagnostics[0]->code)->toBe('non_readonly_field');
    expect($domainReport->diagnostics[0]->message)
        ->toContain('Non-readonly field $this->balance')
        ->toContain('ambiguous')
        ->toContain('Remember() (Later)');

    $source = MethodSource::resolve(MutableAccount::class, 'deposit');
    $field = new FieldAccessExpression(
        new ThisExpression(ExpressionType::ValueObject, valueObjectClass: MutableAccount::class),
        'balance',
        ExpressionType::Integer,
    );
    $clause = new ContractClause(
        ContractClauseKind::Ensures,
        new BinaryExpression(BinaryOperator::Equal, $field, new IntegerLiteral(0)),
        $source->span,
        \Pest\Formal\Contract\ContractSource::Attribute,
    );
    $manual = new MethodContract(
        source: $source,
        parameters: [],
        result: new \Pest\Formal\Contract\ContractResult(ExpressionType::Integer, $source->span),
        requires: [],
        ensures: [$clause],
    );

    expect(fn() => (new ContractEvidenceReporter())->sampledPhpCheck($manual, fn(): int => 0, [[]]))
        ->toThrow(InvalidArgumentException::class, 'Non-readonly field $this->balance');
    expect(fn() => (new ContractChecker())->checkContract($manual, fn(): int => 0))
        ->toThrow(InvalidArgumentException::class, 'Non-readonly field $this->balance');
});

it('treats $this as the enum case for ===, self::Case and exhaustive match, and generates enum receivers', function (): void {
    $contract = (new MethodContractDiscovery())->discover(OrderState::class, 'isDraft');
    expect($contract->requires[0]->format())->toContain('$this === \PestFormalFixture\Issue64\OrderState::Draft')
        ->toContain('2 === 2')
        ->toContain('false === false');
    expect($contract->ensures[0]->format())
        ->toBe('match ($this) { \PestFormalFixture\Issue64\OrderState::Draft => true, \PestFormalFixture\Issue64\OrderState::Confirmed => false, \PestFormalFixture\Issue64\OrderState::Shipped => false }');

    $passing = (new ContractChecker())->check(OrderState::class, 'isDraft', seed: 1);
    expect($passing->isSuccessful())->toBeTrue($passing->describe());
    expect($passing->evidence->details['checkedSamples'])->toBe(1);

    $confirm = (new ContractChecker())->check(OrderState::class, 'confirm', seed: 1);
    expect($confirm->isSuccessful())->toBeTrue($confirm->describe());

    $all = (new MethodContractDiscovery())->discover(OrderState::class, 'allCases');
    $generated = (new ContractInputGenerator())->generate($all, seed: 1);
    expect(array_map(static fn(array $sample): string => $sample[ThisExpression::ASSIGNMENT_KEY]->name, $generated))
        ->toBe(['Draft', 'Confirmed', 'Shipped']);

    $allResult = (new ContractChecker())->check(OrderState::class, 'allCases', seed: 1);
    expect($allResult->isSuccessful())->toBeTrue($allResult->describe());
    expect($allResult->evidence->details['checkedSamples'])->toBe(3);
});

it('refuses $this in a static method with a diagnostic naming $this and static', function (): void {
    try {
        (new MethodContractDiscovery())->discover(StaticUsesThis::class, 'bad');
        $this->fail('Expected a static $this refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())
            ->toContain('$this is not available in static method')
            ->toContain('no receiver object');
        expect($exception->span?->file)->toBe(issue64ContractFile());
    }
});

it('reads int, bool and enum constants through self and refuses unsupported constants by name', function (): void {
    $contract = (new MethodContractDiscovery())->discover(ConstantCases::class, 'bounded');
    expect($contract->requires[0]->format())
        ->toBe('((((0 <= $x) && ($x <= 10)) && true) && (\PestFormalFixture\Issue64\Currency::USD === \PestFormalFixture\Issue64\Currency::USD))');

    foreach ([
        ['badString', 'ConstantCases::NAME', 'type string'],
        ['badFloat', 'ConstantCases::RATE', 'type float'],
        ['unknown', 'ConstantCases::MISSING', 'Unknown class constant'],
    ] as [$method, $construct, $needle]) {
        try {
            (new MethodContractDiscovery())->discover(ConstantCases::class, $method);
            $this->fail("Expected a refusal for {$method}.");
        } catch (ParseException $exception) {
            expect($exception->getMessage())->toContain($construct)->toContain($needle);
            expect($exception->getMessage())->not->toContain('unknown enum case');
        }
    }

    $direct = (new DomainContractResolver())->validateMethod(InvalidDomain\BadConstants::class, 'label');
    expect($direct->diagnostics[0]->code)->toBe('unsupported_constant_type');
    expect($direct->diagnostics[0]->message)
        ->toContain('BadConstants::NAME')
        ->toContain('type string');

    $missing = (new DomainContractResolver())->validateMethod(InvalidDomain\BadConstants::class, 'missing');
    expect($missing->diagnostics[0]->code)->toBe('unknown_constant');
    expect($missing->diagnostics[0]->message)
        ->toContain('Unknown class constant')
        ->toContain('BadConstants::MISSING')
        ->not->toContain('enum case');
});

it('accepts static::CONSTANT only when the class or constant is final or the class is an enum', function (): void {
    expect((new MethodContractDiscovery())->discover(FinalLimits::class, 'bounded')->requires[0]->format())
        ->toBe('($x <= 5)');
    expect((new MethodContractDiscovery())->discover(FinalConstantLimits::class, 'bounded')->requires[0]->format())
        ->toBe('($x <= 5)');
    expect((new MethodContractDiscovery())->discover(OrderState::class, 'alwaysTrue')->requires[0]->format())
        ->toBe('(\PestFormalFixture\Issue64\OrderState::Draft === \PestFormalFixture\Issue64\OrderState::Draft)');

    try {
        (new MethodContractDiscovery())->discover(LooseLimits::class, 'bounded');
        $this->fail('Expected a non-final static constant refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())
            ->toContain('static::LIMIT')
            ->toContain('subclass may change it');
    }

    $report = (new DomainContractResolver())->validateMethod(InvalidDomain\LooseLimits::class, 'bounded');
    expect($report->diagnostics[0]->code)->toBe('static_constant_not_final');
    expect($report->diagnostics[0]->message)
        ->toContain('static::LIMIT')
        ->toContain('subclass may change it');
});

it('resolves self parameters and self/static return types with strict value-object fields', function (): void {
    $add = (new MethodContractDiscovery())->discover(Amount::class, 'add');
    expect($add->parameters[0]->type)->toBe(ExpressionType::ValueObject);
    expect($add->parameters[0]->valueObjectClass)->toBe(Amount::class);
    expect($add->result->valueObjectClass)->toBe(Amount::class);
    expect($add->requires[0]->format())->toContain('($other->value <= 100)');

    $scaled = (new MethodContractDiscovery())->discover(Amount::class, 'scaled');
    expect($scaled->result->valueObjectClass)->toBe(Amount::class);
    expect($scaled->ensures[0]->format())->toBe('($this->scaled($delta)->value === ($this->value + $delta))');

    $checker = new ContractChecker();
    expect($checker->check(Amount::class, 'add', seed: 2)->isSuccessful())->toBeTrue();
    expect($checker->check(Amount::class, 'scaled', seed: 2)->isSuccessful())->toBeTrue();

    $valid = (new DomainContractResolver())->validateMethod(ValidDomain\Amount::class, 'add');
    expect($valid->isValid())->toBeTrue($valid->describe());

    $report = (new DomainContractResolver())->validateMethod(ValidDomain\Amount::class, 'same');
    expect($report->isValid())->toBeTrue($report->describe());
});

it('resolves trait method contracts against the class that uses the trait', function (): void {
    $contract = (new MethodContractDiscovery())->discover(TraitUser::class, 'traitValue');
    expect($contract->target())->toBe(TraitUser::class . '::traitValue');
    expect($contract->requires[0]->format())->toContain('$this->hidden >= 0');
    expect($contract->ensures[0]->format())
        ->toBe('($this->traitValue($x) === ($this->hidden + $x))');
    expect($contract->result->type)->toBe(ExpressionType::Integer);

    $static = (new MethodContractDiscovery())->discover(TraitUser::class, 'traitIdentity');
    expect($static->ensures[0]->format())->toBe('(self::traitIdentity($x) === $x)');

    $checker = new ContractChecker();
    expect($checker->check(TraitUser::class, 'traitValue', seed: 4)->isSuccessful())->toBeTrue();
    expect($checker->check(TraitUser::class, 'traitIdentity', seed: 4)->isSuccessful())->toBeTrue();

    $domain = new DomainContractResolver();
    expect($domain->validateMethod(ValidDomain\TraitUser::class, 'traitValue')->isValid())->toBeTrue();
    expect($domain->validateMethod(ValidDomain\TraitUser::class, 'traitIdentity')->isValid())->toBeTrue();
});

it('accepts the same $this and self notation in contract() closures through an explicit receiver parameter', function (): void {
    $attribute = (new MethodContractDiscovery())->discover(Limits::class, 'withTolerance');
    $closure = contract(Limits::class, 'withTolerance')
        ->receiver('subject')
        ->requires(fn($subject, $percent) => $subject->used <= self::MAX_PERCENT
            && self::STRICT
            && self::DEFAULT_CURRENCY === \PestFormalFixture\Issue64\Currency::USD
            && 0 <= $percent
            && $percent <= 10)
        ->ensures(fn($r, $subject, $percent) => $r->amount === $subject->amount)
        ->discover();

    expect($closure->fingerprint())->toBe($attribute->fingerprint());
    expect($closure->requires[0]->canonical())->toBe($attribute->requires[0]->canonical());
    expect($closure->ensures[0]->canonical())->toBe($attribute->ensures[0]->canonical());

    ContractRegistry::resetDefault();
    $enumAttribute = (new MethodContractDiscovery())->discover(OrderState::class, 'isDraft');
    $enumClosure = contract(OrderState::class, 'isDraft')
        ->receiver('state')
        ->requires(fn($state) => $state === self::Draft
            && self::MAX_STEPS === 2
            && self::RETRYABLE === false)
        ->ensures(fn($r, $state) => match ($state) {
            self::Draft => true,
            self::Confirmed => false,
            self::Shipped => false,
        })
        ->discover();
    expect($enumClosure->fingerprint())->toBe($enumAttribute->fingerprint());

    ContractRegistry::resetDefault();
    $traitAttribute = (new MethodContractDiscovery())->discover(TraitUser::class, 'traitValue');
    $traitClosure = contract(TraitUser::class, 'traitValue')
        ->receiver('selfObject')
        ->requires(fn($selfObject, $x) => $selfObject->hidden >= self::MIN
            && $selfObject->hidden <= 100
            && 0 <= $x
            && $x <= 10)
        ->ensures(fn($r, $selfObject, $x) => $r === $selfObject->hidden + $x)
        ->discover();
    expect($traitClosure->fingerprint())->toBe($traitAttribute->fingerprint());
});

it('refuses bare $this in contract() closures, receiver parameter collisions and receiver-first Ensures', function (): void {
    try {
        contract(Limits::class, 'withTolerance')
            ->requires(fn($percent) => $this->used >= 0)
            ->discover();
        $this->fail('Expected a closure $this refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())
            ->toContain('$this in a contract() closure')
            ->toContain('test object')
            ->toContain('receiver(');
    }

    ContractRegistry::resetDefault();

    try {
        contract(Limits::class, 'withTolerance')
            ->receiver('percent')
            ->requires(fn($percent) => $percent >= 0)
            ->discover();
        $this->fail('Expected a receiver collision refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())->toContain('receiver parameter $percent collides');
    }

    ContractRegistry::resetDefault();

    try {
        contract(Limits::class, 'withTolerance')
            ->receiver('subject')
            ->ensures(fn($subject) => true)
            ->discover();
        $this->fail('Expected a receiver-first Ensures refusal.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())->toContain('first Ensures closure parameter is the contract result');
    }
});

it('generates, builds, discards and shrinks receiver objects in checkContract failures', function (): void {
    $limitsInput = (new ContractInputGenerator())->generate(
        (new MethodContractDiscovery())->discover(Limits::class, 'withTolerance'),
        seed: 1,
    );
    expect($limitsInput[0])->toHaveKey(ThisExpression::ASSIGNMENT_KEY);
    expect($limitsInput[0][ThisExpression::ASSIGNMENT_KEY])->toHaveKeys(['amount', 'used']);

    $mappings = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(MappedAmount::class)->integer('value')->build($mappings);
    $mapped = (new ContractChecker(mappings: $mappings))->check(MappedAmount::class, 'grow', seed: 1);
    expect($mapped->isSuccessful())->toBeTrue($mapped->describe());

    $boxMappings = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(MappedBox::class)->integer('size')->build($boxMappings);
    $box = (new ContractChecker(mappings: $boxMappings))->check(MappedBox::class, 'grow', seed: 1);
    expect($box->isSuccessful())->toBeFalse();
    expect($box->evidence->details['failure']['assignments'][ThisExpression::ASSIGNMENT_KEY]['size'])->toBe(51);
    expect($box->evidence->details['failure']['receiver'])->toContain(MappedBox::class . '{size: 51}');
    expect($box->minimization?->originalValues[ThisExpression::ASSIGNMENT_KEY]['size'])->toBe(100);
    expect($box->minimization?->minimizedValues[ThisExpression::ASSIGNMENT_KEY]['size'])->toBe(51);
    expect($box->minimization?->improved)->toBeTrue();
    expect($box->describe())
        ->toContain('receiver ' . MappedBox::class . '{size: 51}')
        ->toContain('"$this":{"size":51}');

    $hiddenMappings = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(HiddenBox::class)
        ->field('minorUnits', MappedType::integer(), property: 'amount', accessor: 'amount')
        ->factory('of')
        ->build($hiddenMappings);
    $hidden = (new ContractChecker(mappings: $hiddenMappings))->check(HiddenBox::class, 'grow', seed: 1);
    expect($hidden->isSuccessful())->toBeTrue($hidden->describe());
    expect($hidden->evidence->details['checkedSamples'])->toBeGreaterThan(0);

    $positive = (new ContractChecker())->check(PositiveBox::class, 'shift', seed: 1);
    expect($positive->isSuccessful())->toBeTrue($positive->describe());
    expect($positive->evidence->details['discardedSamples'])->toBeGreaterThan(0);
    $discarded = $positive->evidence->details['discarded'][0];
    expect($discarded['kind'])->toBe('construction');
    expect($discarded['call'])->toBe('$this');
    expect($discarded['assignments'][ThisExpression::ASSIGNMENT_KEY])->toHaveKey('size');
    expect($discarded['error'])->toContain('size must be non-negative');
    expect($positive->describe())
        ->toContain('Discarded input:')
        ->toContain('constructor/factory for $this refused');
});

it('shows the enum receiver in failures and counts all generated enum cases', function (): void {
    $result = (new ContractChecker())->check(OrderState::class, 'alwaysTrue', seed: 1);

    expect($result->isSuccessful())->toBeFalse();
    expect($result->evidence->details['failure']['assignments'][ThisExpression::ASSIGNMENT_KEY])
        ->toBe(OrderState::class . '::Confirmed');
    expect($result->evidence->details['failure']['receiver'])->toBe(OrderState::class . '::Confirmed');
    expect($result->describe())
        ->toContain('receiver ' . OrderState::class . '::Confirmed')
        ->toContain('"$this":"PestFormalFixture\\\\Issue64\\\\OrderState::Confirmed"');
});

it('fails closed when modelProof sees a receiver condition and evaluates $this in DeclaredSemantics', function (): void {
    $contract = (new MethodContractDiscovery())->discover(OrderState::class, 'isDraft');
    $property = (new PropertyParser())->parse(
        'receiver dummy property',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => $x >= 0,
        fn($x) => $x >= 0,
    );
    $failed = new VerificationResult(
        status: VerificationStatus::ProofFailed,
        module: 'GeneratedObligation',
        declaration: 'PestFormalGenerated.obligation_failed',
        message: 'not proved',
    );
    $evidence = (new ContractEvidenceReporter())->modelProof($contract, $property, $failed);

    expect($evidence->kind)->toBe(ContractEvidenceKind::ModelProof);
    expect($evidence->status)->toBe(VerificationOutcomeStatus::Unsupported);
    expect($evidence->isSuccessful())->toBeFalse();
    expect($evidence->details['reason'])->toBe('unsupported_receiver_in_condition');
    expect($evidence->summary)->toContain('$this')
        ->toContain('no Lean model')
        ->toContain('checkContract');

    $requires = (new MethodContractDiscovery())->discover(OrderState::class, 'isDraft')->requires[0]->expression;
    $semantics = new DeclaredSemantics();
    expect($semantics->evaluate($requires, [ThisExpression::ASSIGNMENT_KEY => OrderState::Draft]))->toBeTrue();
    expect($semantics->evaluate($requires, [ThisExpression::ASSIGNMENT_KEY => OrderState::Confirmed]))->toBeFalse();
});

it('validates and types enum, receiver, constant and trait contracts identically in Pest and PHPStan', function (): void {
    $resolver = new DomainContractResolver();

    foreach ([
        [ValidDomain\Stage::class, 'isDraft'],
        [ValidDomain\Limits::class, 'withTolerance'],
        [ValidDomain\TraitUser::class, 'traitValue'],
        [ValidDomain\TraitUser::class, 'traitIdentity'],
        [ValidDomain\Amount::class, 'add'],
    ] as [$class, $method]) {
        $report = $resolver->validateMethod($class, $method);
        expect($report->isValid())->toBeTrue($class . '::' . $method . "\n" . $report->describe());
    }

    $invalid = [
        [InvalidDomain\MutableBalance::class, 'reset', 'non_readonly_field', 'Non-readonly field'],
        [InvalidDomain\StaticReceiver::class, 'bad', 'static_receiver', '$this is not available in static method'],
        [InvalidDomain\BadConstants::class, 'label', 'unsupported_constant_type', 'BadConstants::NAME'],
        [InvalidDomain\BadConstants::class, 'rate', 'unsupported_constant_type', 'BadConstants::RATE'],
        [InvalidDomain\BadConstants::class, 'missing', 'unknown_constant', 'BadConstants::MISSING'],
        [InvalidDomain\LooseLimits::class, 'bounded', 'static_constant_not_final', 'subclass may change it'],
        [InvalidDomain\Stage::class, 'badField', 'invalid_field_access', 'enum method'],
    ];

    foreach ($invalid as [$class, $method, $code, $needle]) {
        $report = $resolver->validateMethod($class, $method);
        expect($report->isValid())->toBeFalse($class . '::' . $method);
        expect($report->diagnostics[0]->code)->toBe($code, $class . '::' . $method);
        expect($report->diagnostics[0]->message)->toContain($needle);
    }

    $valid = issue64Phpstan('phpstan-issue64-valid.neon');
    expect($valid['exit'])->toBe(0, $valid['output']);
    expect($valid['json']['totals']['file_errors'])->toBe(0);

    $bad = issue64Phpstan('phpstan-issue64-invalid.neon');
    expect($bad['exit'])->toBe(1, $bad['output']);
    expect($bad['json']['totals']['file_errors'])->toBe(7);
    $messages = $bad['json']['files'][Tools::root() . '/fixtures/domain/Issue64Invalid.php']['messages'];
    $joined = implode("\n", array_map(static fn(array $message): string => $message['message'], $messages));
    expect($joined)->toContain('Non-readonly field $this->balance')
        ->toContain('$this is not available in static method')
        ->toContain('Unsupported class constant PestFormalFixture\Domain\Issue64Invalid\BadConstants::NAME')
        ->toContain('Unsupported class constant PestFormalFixture\Domain\Issue64Invalid\BadConstants::RATE')
        ->toContain('Unknown class constant PestFormalFixture\Domain\Issue64Invalid\BadConstants::MISSING')
        ->toContain('static::LIMIT')
        ->toContain('subclass may change it')
        ->toContain('not supported on $this in enum method');
});

/**
 * @return array<string, mixed>
 */
function issue64Phpstan(string $config): array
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
