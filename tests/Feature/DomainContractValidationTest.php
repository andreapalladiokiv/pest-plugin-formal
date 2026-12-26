<?php

declare(strict_types=1);

use Pest\Formal\Domain\Contract\DomainContractResolver;
use Pest\Formal\Domain\Contract\DomainContractValidator;
use Pest\Formal\Domain\Contract\DomainContractViolation;
use Pest\Formal\Domain\Contract\ResolvedTypeKind;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Tests\Support\Tools;
use PestFormalFixture\Domain\BrokenMoneyContract;
use PestFormalFixture\Domain\FixtureMappingProvider;
use PestFormalFixture\Domain\MoneyLedger;
use Pest\Formal\Domain\ValueObjectMapping;

require_once __DIR__ . '/../../fixtures/domain/PaymentState.php';
require_once __DIR__ . '/../../fixtures/domain/EmptyState.php';
require_once __DIR__ . '/../../fixtures/domain/FixtureMappingProvider.php';
require_once __DIR__ . '/../../fixtures/domain/PositiveTraitContract.php';
require_once __DIR__ . '/../../fixtures/domain/DomainContracts.php';
require_once __DIR__ . '/../../fixtures/domain/InvalidDomainContracts.php';
require_once __DIR__ . '/../../fixtures/domain/NamespaceResolutionContracts.php';
require_once __DIR__ . '/../../fixtures/domain/InvalidDomainOperators.php';
require_once __DIR__ . '/../../fixtures/domain/InvalidDomainCallContracts.php';

function domainContractFixtureRegistry(): ValueObjectMappingRegistry
{
    $registry = new ValueObjectMappingRegistry();
    (new FixtureMappingProvider())->register($registry);

    return $registry;
}

it('validates the passing Money domain contract through the shared Pest adapter', function (): void {
    $validator = new DomainContractValidator(domainContractFixtureRegistry());
    $report = $validator->validate(MoneyLedger::class, 'subtractSameCurrency');

    expect($report->isValid())->toBeTrue($report->describe());
    expect($report->diagnostics)->toBe([]);
    expect($report->clauseCount)->toBe(3);
    expect($report->target())->toBe(MoneyLedger::class . '::subtractSameCurrency');
    expect($report->parameters['left']->kind)->toBe(ResolvedTypeKind::ValueObject);
    expect($report->parameters['left']->className)->toBe(\PestFormalFixture\Domain\Money::class);
    expect($report->parameters['right']->kind)->toBe(ResolvedTypeKind::ValueObject);
    expect($report->result?->className)->toBe(\PestFormalFixture\Domain\Money::class);
    expect($report->describe())->toContain('Status: valid')
        ->toContain('$left: value object ' . \PestFormalFixture\Domain\Money::class)
        ->toContain('Result: value object ' . \PestFormalFixture\Domain\Money::class);
    expect($report->toArray()['valid'])->toBeTrue();
    expect($report->toArray()['clauseCount'])->toBe(3);

    $asserted = $validator->assertValid(MoneyLedger::class, 'subtractSameCurrency');
    expect($asserted->isValid())->toBeTrue();

    $static = $validator->validate(\PestFormalFixture\Domain\StaticMoneyLedger::class, 'subtract');
    expect($static->isValid())->toBeTrue($static->describe());
    expect($static->clauseCount)->toBe(3);
});

it('validates contract attributes whose namespace or member names use different case', function (): void {
    $report = (new DomainContractValidator(domainContractFixtureRegistry()))
        ->validate(\PestFormalFixture\Domain\LowercaseAttributeMoneyContract::class, 'sameCurrency');

    expect($report->isValid())->toBeTrue($report->describe());
    expect($report->clauseCount)->toBe(1);
    expect($report->parameters['left']->className)->toBe(\PestFormalFixture\Domain\Money::class);
});

it('reports misspelled fields, stale enum cases and incompatible operand types with locations', function (): void {
    $validator = new DomainContractValidator(domainContractFixtureRegistry());
    $cases = [
        ['staleEnumCase', 'stale_enum_case', 12, 'Unknown enum case PestFormalFixture\\Domain\\Currency::JPY; declared cases: USD, EUR.'],
        ['misspelledField', 'unknown_field', 18, 'Unknown field minorUnit on value object PestFormalFixture\\Domain\\Money; mapped fields: minorUnits, currency.'],
        ['incompatibleOperands', 'incompatible_operands', 24, 'Operator === cannot combine integer and enum PestFormalFixture\\Domain\\Currency (incompatible operand types).'],
    ];

    foreach ($cases as [$method, $code, $line, $message]) {
        $report = $validator->validate(BrokenMoneyContract::class, $method);

        expect($report->isValid())->toBeFalse();
        expect($report->diagnostics)->toHaveCount(1, $method);
        $diagnostic = $report->diagnostics[0];
        expect($diagnostic->code)->toBe($code);
        expect($diagnostic->message)->toBe($message);
        expect($diagnostic->span->file)->toEndWith('fixtures/domain/InvalidDomainContracts.php');
        expect($diagnostic->span->startLine)->toBe($line);
        expect($diagnostic->span->startColumn)->toBeGreaterThan(1);
        expect($diagnostic->describe())->toContain('InvalidDomainContracts.php:' . $line . ':')
            ->toContain($code)
            ->toContain($message);
        expect($report->describe())->toContain('Status: invalid (1 diagnostic(s))')
            ->toContain('InvalidDomainContracts.php:' . $line . ':');

        expect(fn() => $report->assertValid())
            ->toThrow(DomainContractViolation::class, $message);
        expect(fn() => $validator->assertValid(BrokenMoneyContract::class, $method))
            ->toThrow(DomainContractViolation::class);
    }
});

it('resolves unqualified class names through imports and the current namespace without global fallback', function (): void {
    $registry = new ValueObjectMappingRegistry();
    ValueObjectMapping::define(\PestFormalFixture\Domain\NamespaceResolution\LocalWallet::class)
        ->integer('units')
        ->enum('currency', \PestFormalFixture\Domain\NamespaceResolution\SharedCurrency::class)
        ->build($registry);
    ValueObjectMapping::define(\PestFormalFixture\Domain\NamespaceResolution\GlobalWallet::class)
        ->integer('units')
        ->enum('currency', \SharedCurrency::class)
        ->build($registry);

    $validator = new DomainContractValidator($registry);
    $local = $validator->validate(\PestFormalFixture\Domain\NamespaceResolution\LocalNamespaceContract::class, 'isUsd');
    expect($local->isValid())->toBeTrue($local->describe());
    expect($local->parameters['w']->className)->toBe(\PestFormalFixture\Domain\NamespaceResolution\LocalWallet::class);

    $tautology = $validator->validate(\PestFormalFixture\Domain\NamespaceResolution\LocalNamespaceContract::class, 'localTautology');
    expect($tautology->isValid())->toBeTrue($tautology->describe());

    $imported = $validator->validate(\PestFormalFixture\Domain\NamespaceResolution\ImportedNamespaceContract::class, 'isUsd');
    expect($imported->isValid())->toBeTrue($imported->describe());

    $qualified = $validator->validate(\PestFormalFixture\Domain\NamespaceResolution\FullyQualifiedNamespaceContract::class, 'globalTautology');
    expect($qualified->isValid())->toBeTrue($qualified->describe());

    $globalOnly = $validator->validate(\PestFormalFixture\Domain\NamespaceFallback\GlobalOnlyContract::class, 'unqualified');
    expect($globalOnly->isValid())->toBeFalse();
    expect($globalOnly->diagnostics)->toHaveCount(1);
    expect($globalOnly->diagnostics[0]->code)->toBe('unknown_type');
    expect($globalOnly->diagnostics[0]->message)
        ->toContain('Unknown contract parameter $mode type PestFormalFixture\\Domain\\NamespaceFallback\\GlobalMode');

    $explicit = $validator->validate(\PestFormalFixture\Domain\NamespaceFallback\ExplicitGlobalContract::class, 'explicit');
    expect($explicit->isValid())->toBeTrue($explicit->describe());
    expect($explicit->parameters['mode']->className)->toBe('GlobalMode');

    $importedGlobal = $validator->validate(\PestFormalFixture\Domain\NamespaceFallback\ImportedGlobalContract::class, 'imported');
    expect($importedGlobal->isValid())->toBeTrue($importedGlobal->describe());
    expect($importedGlobal->parameters['mode']->className)->toBe('GlobalMode');
});

it('resolves domain contract attributes declared on trait methods used by a class', function (): void {
    $report = (new DomainContractValidator(domainContractFixtureRegistry()))
        ->validate(\PestFormalFixture\Domain\TraitContractConsumer::class, 'positiveTrait');

    expect($report->isValid())->toBeTrue($report->describe());
    expect($report->clauseCount)->toBe(1);
    expect($report->parameters['a']->kind)->toBe(ResolvedTypeKind::Integer);
    expect($report->result?->kind)->toBe(ResolvedTypeKind::Boolean);

    $methodSource = \Pest\Formal\Source\MethodSource::resolve(\PestFormalFixture\Domain\TraitContractConsumer::class, 'positiveTrait');
    expect($methodSource->target())->toBe(\PestFormalFixture\Domain\TraitContractConsumer::class . '::positiveTrait');
    expect($methodSource->file)->toEndWith('fixtures/domain/PositiveTraitContract.php');

    $contract = (new \Pest\Formal\Contract\MethodContractDiscovery())
        ->discover(\PestFormalFixture\Domain\TraitContractConsumer::class, 'positiveTrait');
    expect($contract->requires)->toHaveCount(1);
    expect($contract->requires[0]->format())->toBe('(0 <= $a)');
});

it('rejects unsupported Boolean operators and value-object identity comparisons with locations', function (): void {
    $validator = new DomainContractValidator(domainContractFixtureRegistry());
    $cases = [
        ['valueObjectIdentity', 'unsupported_operator', 'object identity'],
        ['disjunction', 'unsupported_operator', 'Operator || is not supported'],
        ['negation', 'unsupported_operator', 'Logical negation ! is not supported'],
        ['valueObjectNotIdentity', 'unsupported_operator', 'structural equality'],
    ];

    foreach ($cases as [$method, $code, $needle]) {
        $report = $validator->validate(\PestFormalFixture\Domain\InvalidDomainOperatorsContract::class, $method);
        expect($report->isValid())->toBeFalse($method);
        expect($report->diagnostics[0]->code)->toBe($code, $method);
        expect($report->diagnostics[0]->message)->toContain($needle);
        expect($report->diagnostics[0]->span->file)->toEndWith('fixtures/domain/InvalidDomainOperators.php');
        expect($report->diagnostics[0]->span->startLine)->toBeGreaterThan(0);
    }

    $phpstan = runDomainPhpstan('phpstan-invalid-operators.neon');
    expect($phpstan['exit'])->toBe(1, $phpstan['output']);
    expect($phpstan['json']['totals']['file_errors'])->toBe(4);
    $messages = $phpstan['json']['files'][Tools::root() . '/fixtures/domain/InvalidDomainOperators.php']['messages'];

    foreach ($cases as $index => [$method, , $needle]) {
        $diagnostic = $validator->validate(\PestFormalFixture\Domain\InvalidDomainOperatorsContract::class, $method)->diagnostics[0];
        expect($messages[$index]['line'])->toBe($diagnostic->span->startLine);
        expect($messages[$index]['message'])->toContain($needle);
    }
});

it('rejects empty match clauses with sourced diagnostics through Pest and PHPStan', function (): void {
    $validator = new DomainContractValidator(domainContractFixtureRegistry());
    $report = $validator->validate(\PestFormalFixture\Domain\EmptyMatchContract::class, 'emptyMatch');

    expect($report->isValid())->toBeFalse();
    expect($report->diagnostics)->toHaveCount(1);
    expect($report->diagnostics[0]->code)->toBe('empty_match');
    expect($report->diagnostics[0]->message)
        ->toContain('Match expression on finite enum PestFormalFixture\\Domain\\EmptyState')
        ->toContain('at least one case arm');
    expect($report->diagnostics[0]->span->file)->toEndWith('fixtures/domain/InvalidDomainContracts.php');
    expect($report->diagnostics[0]->span->startLine)->toBeGreaterThan(0);
});

it('fails closed on missing mappings, unknown variables and non-boolean clauses', function (): void {
    $unmapped = (new DomainContractResolver())->validateMethod(MoneyLedger::class, 'subtractSameCurrency');
    expect($unmapped->isValid())->toBeFalse();
    expect($unmapped->diagnostics[0]->code)->toBe('unmapped_value_object');
    expect($unmapped->diagnostics[0]->message)->toContain('not explicitly mapped');
    expect($unmapped->diagnostics[0]->span->file)->toEndWith('fixtures/domain/DomainContracts.php');

    $registry = domainContractFixtureRegistry();
    $report = (new DomainContractValidator($registry))->validate(\PestFormalFixture\Domain\MoneyLedger::class, 'missingMethod');
    expect($report->isValid())->toBeFalse();
    expect($report->diagnostics[0]->code)->toBe('unknown_method');
    expect($report->diagnostics[0]->span->file)->toEndWith('fixtures/domain/DomainContracts.php');
});

/**
 * @return array<string, mixed>
 */
function runDomainPhpstan(string $config): array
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

it('runs the optional PHPStan rule against passing and invalid Money fixtures', function (): void {
    $passing = runDomainPhpstan('phpstan-passing.neon');
    expect($passing['exit'])->toBe(0, $passing['output']);
    expect($passing['json']['totals']['file_errors'])->toBe(0);

    $invalid = runDomainPhpstan('phpstan-invalid.neon');
    expect($invalid['exit'])->toBe(1, $invalid['output']);
    expect($invalid['json']['totals']['file_errors'])->toBe(5);
    $messages = $invalid['json']['files'][Tools::root() . '/fixtures/domain/InvalidDomainContracts.php']['messages'];
    expect($messages)->toHaveCount(5);

    $validator = new DomainContractValidator(domainContractFixtureRegistry());
    $expected = [
        $validator->validate(BrokenMoneyContract::class, 'staleEnumCase')->diagnostics[0],
        $validator->validate(BrokenMoneyContract::class, 'misspelledField')->diagnostics[0],
        $validator->validate(BrokenMoneyContract::class, 'incompatibleOperands')->diagnostics[0],
        $validator->validate(\PestFormalFixture\Domain\LowercaseBrokenContract::class, 'unknownReference')->diagnostics[0],
        $validator->validate(\PestFormalFixture\Domain\EmptyMatchContract::class, 'emptyMatch')->diagnostics[0],
    ];

    foreach ($expected as $index => $diagnostic) {
        expect($messages[$index]['line'])->toBe($diagnostic->span->startLine);
        expect($messages[$index]['message'])->toContain($diagnostic->describe());
        expect($messages[$index]['message'])->toContain($diagnostic->message);
    }

    expect($messages[0]['message'])->toContain('Unknown enum case')
        ->toContain('Currency::JPY');
    expect($messages[1]['message'])->toContain('Unknown field minorUnit');
    expect($messages[2]['message'])->toContain('incompatible operand types');
    expect($messages[3]['message'])->toContain('Unknown contract variable $missing');
    expect($messages[4]['message'])->toContain('must enumerate at least one case arm');
});

it('documents shared Pest and optional PHPStan domain contract validation', function (): void {
    $documentation = (string) file_get_contents(Tools::root() . '/docs/domain-contracts.md');
    $readme = (string) file_get_contents(Tools::root() . '/README.md');
    $ci = (string) file_get_contents(Tools::root() . '/.github/workflows/ci.yml');

    expect($documentation)->toContain('Domain contract validation')
        ->toContain('shared')
        ->toContain('PHPStan')
        ->toContain('optional')
        ->toContain('DomainContractRule')
        ->toContain('ValueObjectMappingProvider')
        ->toContain('misspelled')
        ->toContain('stale enum')
        ->toContain('incompatible operand')
        ->toContain('DomainContractResolver')
        ->toContain('fixtures/domain/phpstan-passing.neon');
    expect($readme)->toContain('docs/domain-contracts.md');
    expect($ci)->toContain('phpstan-passing.neon')
        ->toContain('phpstan-invalid.neon');
});


it('validates field access on self-call results and a parameter named result through Pest and PHPStan', function (): void {
    $validator = new DomainContractValidator(domainContractFixtureRegistry());
    $report = $validator->validate(\PestFormalFixture\Domain\ResultParameterMoneyLedger::class, 'sub');

    expect($report->isValid())->toBeTrue($report->describe());
    expect($report->clauseCount)->toBe(3);
    expect(array_keys($report->parameters))->toBe(['result', 'right']);
    expect($report->result?->className)->toBe(\PestFormalFixture\Domain\Money::class);

    $passtest = runDomainPhpstan('phpstan-passing.neon');
    expect($passtest['exit'])->toBe(0, $passtest['output']);
});

it('accepts other-argument Ensures calls and refuses wrong types, arity, foreign calls and Requires calls in domain contracts', function (): void {
    $validator = new DomainContractValidator(domainContractFixtureRegistry());
    $valid = $validator->validate(\PestFormalFixture\Domain\ExtraArgumentDomainContract::class, 'sum');
    expect($valid->isValid())->toBeTrue($valid->describe());
    expect($valid->clauseCount)->toBe(2);

    $cases = [
        ['subtract', 'sub', 'the contract calls sub, the method is subtract', 12],
        ['countCall', 'count', 'the contract calls count, the method is countCall', 18],
        ['requiresCall', 'countCall', 'there is no result yet', 24],
        ['otherArguments', 'otherArguments', 'must have type boolean', 30],
        ['wrongArity', 'wrongArity', 'with 1 argument(s)', 36],
    ];

    foreach ($cases as [$method, $called, $needle, $line]) {
        $report = $validator->validate(\PestFormalFixture\Domain\InvalidDomainCallContracts::class, $method);

        expect($report->isValid())->toBeFalse($method);
        expect($report->diagnostics)->toHaveCount(1, $method);
        $diagnostic = $report->diagnostics[0];
        expect($diagnostic->code)->toBe('unsupported_call');
        expect($diagnostic->message)->toContain($needle);
        expect($diagnostic->message)->toContain($called);
        expect($diagnostic->span->file)->toEndWith('fixtures/domain/InvalidDomainCallContracts.php');
        expect($diagnostic->span->startLine)->toBe($line);
        expect($diagnostic->span->startColumn)->toBeGreaterThan(1);
    }
});

it('reports the same domain call diagnostics through the optional PHPStan rule', function (): void {
    $phpstan = runDomainPhpstan('phpstan-invalid-calls.neon');
    expect($phpstan['exit'])->toBe(1, $phpstan['output']);
    expect($phpstan['json']['totals']['file_errors'])->toBe(5);

    $file = Tools::root() . '/fixtures/domain/InvalidDomainCallContracts.php';
    $messages = $phpstan['json']['files'][$file]['messages'];
    expect($messages)->toHaveCount(5);

    $validator = new DomainContractValidator(domainContractFixtureRegistry());
    $methods = ['subtract', 'countCall', 'requiresCall', 'otherArguments', 'wrongArity'];

    foreach ($methods as $index => $method) {
        $diagnostic = $validator->validate(\PestFormalFixture\Domain\InvalidDomainCallContracts::class, $method)->diagnostics[0];
        expect($messages[$index]['line'])->toBe($diagnostic->span->startLine);
        expect($messages[$index]['message'])->toContain($diagnostic->message);
    }
});
