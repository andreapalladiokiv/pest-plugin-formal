<?php

declare(strict_types=1);

use Pest\Formal\Contract\ConflictingContractDeclaration;
use Pest\Formal\Contract\ContractClauseKind;
use Pest\Formal\Contract\ContractRegistry;
use Pest\Formal\Contract\ContractSource;
use Pest\Formal\Contract\MethodContract;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableReference;
use Pest\Formal\Tests\Support\Tools;
use PestFormalFixture\Contracts\BooleanContract;
use PestFormalFixture\Contracts\ConflictingSubtraction;
use PestFormalFixture\Contracts\DuplicateSubtractionAttributes;
use PestFormalFixture\Contracts\LowercaseAttributeContract;
use PestFormalFixture\Contracts\NoAttributes;
use PestFormalFixture\Contracts\ReservedResult;
use PestFormalFixture\Contracts\SubtractionAttributes;
use PestFormalFixture\Contracts\UnknownAttributeReference;
use PestFormalFixture\Contracts\UnsupportedType;

use function Pest\Formal\contract;

require_once __DIR__.'/../../fixtures/contracts/ContractMethods.php';

beforeEach(function (): void {
    ContractRegistry::resetDefault();
});

function contractFixtureFile(): string
{
    return realpath(__DIR__.'/../../fixtures/contracts/ContractMethods.php') ?: __DIR__.'/../../fixtures/contracts/ContractMethods.php';
}

/**
 * @return list<VariableReference>
 */
function contractVariableReferences(Expression $expression): array
{
    if ($expression instanceof VariableReference) {
        return [$expression];
    }

    if ($expression instanceof BinaryExpression) {
        return [
            ...contractVariableReferences($expression->left),
            ...contractVariableReferences($expression->right),
        ];
    }

    return [];
}

it('discovers attributes and resolves parameters and result references with source spans', function (): void {
    $contract = (new MethodContractDiscovery)->discover(SubtractionAttributes::class, 'sub');

    expect($contract->target())->toBe(SubtractionAttributes::class.'::sub');
    expect($contract->source->file)->toBe(contractFixtureFile());
    expect($contract->source->span->file)->toBe(contractFixtureFile());
    expect($contract->source->span->startLine)->toBeGreaterThan(0);

    expect(array_map(static fn ($parameter): string => $parameter->name, $contract->parameters))->toBe(['a', 'b']);
    expect($contract->parameters[0]->type)->toBe(ExpressionType::Integer);
    expect($contract->parameters[1]->type)->toBe(ExpressionType::Integer);

    foreach ($contract->parameters as $parameter) {
        expect($parameter->span->file)->toBe(contractFixtureFile());
        expect($parameter->span->startLine)->toBeGreaterThan($contract->source->span->startLine);
        expect($parameter->span->startLine)->toBeGreaterThan(0);
    }

    expect($contract->result->type)->toBe(ExpressionType::Integer);
    expect($contract->result->span->file)->toBe(contractFixtureFile());
    expect($contract->result->span->startLine)->toBeGreaterThan($contract->source->span->startLine);

    expect($contract->requires)->toHaveCount(1);
    expect($contract->ensures)->toHaveCount(1);
    expect($contract->sources)->toBe([ContractSource::Attribute]);
    expect($contract->requires[0]->kind)->toBe(ContractClauseKind::Requires);
    expect($contract->requires[0]->source)->toBe(ContractSource::Attribute);
    expect($contract->requires[0]->format())->toBe('(0 <= $b)');
    expect($contract->requires[0]->span->file)->toBe(contractFixtureFile());
    expect($contract->requires[0]->span->startLine)->toBe($contract->source->span->startLine);
    expect($contract->ensures[0]->format())->toBe('($result === ($a - $b))');
    expect($contract->ensures[0]->span->startLine)->toBe($contract->source->span->startLine + 1);

    $references = contractVariableReferences($contract->ensures[0]->expression);
    expect(array_map(static fn (VariableReference $reference): string => $reference->name, $references))
        ->toContain('result', 'a', 'b');

    foreach ($references as $reference) {
        expect($reference->span)->not->toBeNull();
        expect($reference->span?->file)->toBe(contractFixtureFile());
        expect($reference->span?->startLine)->toBe($contract->source->span->startLine + 1);
    }

    expect($contract->hasDeclarations())->toBeTrue();
    expect($contract->describe())->toContain('Method: '.SubtractionAttributes::class.'::sub');
    expect($contract->describe())->toContain('Requires:')->toContain('Ensures:');
});

it('matches contract attribute class and member names case-insensitively', function (): void {
    $contract = (new MethodContractDiscovery)->discover(LowercaseAttributeContract::class, 'positive');

    expect($contract->hasDeclarations())->toBeTrue();
    expect($contract->sources)->toBe([ContractSource::Attribute]);
    expect($contract->requires)->toHaveCount(1);
    expect($contract->requires[0]->format())->toBe('(0 <= $a)');
    expect($contract->requires[0]->span->file)->toBe(contractFixtureFile());
});

it('collapses duplicate identical clauses within and across declaration sources', function (): void {
    $discovery = new MethodContractDiscovery;
    $attributesOnly = $discovery->discover(DuplicateSubtractionAttributes::class, 'sub');

    expect($attributesOnly->sources)->toBe([ContractSource::Attribute]);
    expect($attributesOnly->requires)->toHaveCount(1);
    expect($attributesOnly->ensures)->toHaveCount(1);
    expect($attributesOnly->requires[0]->format())->toBe('(0 <= $b)');

    contract(DuplicateSubtractionAttributes::class, 'sub')
        ->requires(fn ($a, $b) => 0 <= $b)
        ->requires(fn ($a, $b) => 0 <= $b)
        ->ensures(fn ($result, $a, $b) => $result === $a - $b);

    $merged = $discovery->discover(DuplicateSubtractionAttributes::class, 'sub');
    expect($merged->sources)->toBe([ContractSource::Pest, ContractSource::Attribute]);
    expect($merged->requires)->toHaveCount(1);
    expect($merged->ensures)->toHaveCount(1);
    expect($merged->equalsSemantically($attributesOnly))->toBeTrue();
    expect($merged->fingerprint())->toBe($attributesOnly->fingerprint());
});

it('produces the same contract representation for equivalent Pest and attribute declarations', function (): void {
    $discovery = new MethodContractDiscovery;
    $attributeOnly = $discovery->discover(SubtractionAttributes::class, 'sub');

    $pest = contract(SubtractionAttributes::class, 'sub')
        ->requires(fn ($a, $b) => 0 <= $b)
        ->ensures(fn ($result, $a, $b) => $result === $a - $b);
    $combined = $pest->discover();

    expect($combined->equalsSemantically($attributeOnly))->toBeTrue();
    expect($combined->fingerprint())->toBe($attributeOnly->fingerprint());
    expect($combined->sources)->toBe([ContractSource::Pest, ContractSource::Attribute]);
    expect(array_map(static fn ($clause): string => $clause->canonical(), $combined->requires))
        ->toBe(array_map(static fn ($clause): string => $clause->canonical(), $attributeOnly->requires));
    expect(array_map(static fn ($clause): string => $clause->canonical(), $combined->ensures))
        ->toBe(array_map(static fn ($clause): string => $clause->canonical(), $attributeOnly->ensures));
    expect($combined->requires[0]->source)->toBe(ContractSource::Pest);
    expect($combined->requires[0]->span->file)->toBe(__FILE__);
});

it('rejects conflicting Pest and attribute declarations with both locations', function (): void {
    contract(ConflictingSubtraction::class, 'sub')
        ->requires(fn ($a, $b) => 0 <= $b)
        ->ensures(fn ($result, $a, $b) => $result === $a + $b);

    try {
        (new MethodContractDiscovery)->discover(ConflictingSubtraction::class, 'sub');
        $this->fail('Expected a conflicting contract exception.');
    } catch (ConflictingContractDeclaration $exception) {
        expect($exception->getMessage())->toContain('Conflicting ensures declarations');
        expect($exception->getMessage())->toContain(ConflictingSubtraction::class.'::sub');
        expect($exception->kind)->toBe(ContractClauseKind::Ensures);
        expect($exception->pestClauses)->toHaveCount(1);
        expect($exception->attributeClauses)->toHaveCount(1);
        expect($exception->pestClauses[0]->span->file)->toBe(__FILE__);
        expect($exception->attributeClauses[0]->span->file)->toBe(contractFixtureFile());
        expect($exception->describe())->toContain('Pest declarations:')->toContain('Attribute declarations:');
    }
});

it('keeps attributes optional and supports the model-only contract path', function (): void {
    $contract = (new MethodContractDiscovery)->discover(NoAttributes::class, 'identity');

    expect($contract->hasDeclarations())->toBeFalse();
    expect($contract->isModelOnly())->toBeTrue();
    expect($contract->requires)->toBe([]);
    expect($contract->ensures)->toBe([]);
    expect($contract->sources)->toBe([]);
    expect($contract->fingerprint())->toMatch('/^[0-9a-f]{64}$/');
    expect($contract->describe())->toContain('model-only path');

    $boolContract = (new MethodContractDiscovery)->discover(BooleanContract::class, 'copyFlag');
    expect($boolContract->parameters[0]->type)->toBe(ExpressionType::Boolean);
    expect($boolContract->result->type)->toBe(ExpressionType::Boolean);
    expect($boolContract->requires[0]->format())->toBe('$flag');
    expect($boolContract->ensures[0]->format())->toBe('($result && $flag)');

    $documentation = (string) file_get_contents(Tools::root().'/docs/contracts.md');
    expect($documentation)->toContain('Requires');
    expect($documentation)->toContain('Ensures');
    expect($documentation)->toContain('model-only');
    expect($documentation)->toContain('ADR 0001');
    expect($documentation)->toContain('no-go');
    expect($documentation)->toContain('Attributes are optional');
});

it('rejects invalid contract references and unsupported method types with source locations', function (string $class, string $method, string $message): void {
    try {
        (new MethodContractDiscovery)->discover($class, $method);
        $this->fail('Expected a parse exception.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())->toContain($message);
        expect($exception->getMessage())->toContain(contractFixtureFile().':');
        expect($exception->span)->not->toBeNull();
        expect($exception->span?->file)->toBe(contractFixtureFile());
        expect($exception->span?->startLine)->toBeGreaterThan(0);
    }
})->with([
    [UnsupportedType::class, 'name', 'only int and bool are supported'],
    [ReservedResult::class, 'sub', 'reserved for the contract result reference'],
    [UnknownAttributeReference::class, 'sub', 'Unknown variable $missing'],
]);
