<?php

declare(strict_types=1);

use Pest\Formal\Contract\ConflictingContractDeclaration;
use Pest\Formal\Contract\ContractClauseKind;
use Pest\Formal\Contract\ContractRegistry;
use Pest\Formal\Contract\ContractSource;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\ResultExpression;
use Pest\Formal\Expression\VariableReference;
use Pest\Formal\Tests\Support\Tools;
use PestFormalFixture\Contracts\BooleanContract;
use PestFormalFixture\Contracts\ConflictingSubtraction;
use PestFormalFixture\Contracts\CountCallContract;
use PestFormalFixture\Contracts\ForeignCallContract;
use PestFormalFixture\Contracts\MissingArgumentCallContract;
use PestFormalFixture\Contracts\OtherArgumentsContract;
use PestFormalFixture\Contracts\RequiresCallContract;
use PestFormalFixture\Contracts\ReservedResult;
use PestFormalFixture\Contracts\ResultParameterIndependentContract;
use PestFormalFixture\Contracts\DuplicateSubtractionAttributes;
use PestFormalFixture\Contracts\LowercaseAttributeContract;
use PestFormalFixture\Contracts\NoAttributes;
use PestFormalFixture\Contracts\SubtractionAttributes;
use PestFormalFixture\Contracts\UnknownAttributeReference;
use PestFormalFixture\Contracts\UnsupportedType;
use PestFormalFixture\Contracts\NestedCallContract;
use PestFormalFixture\Contracts\WrongArgumentTypeContract;
use PestFormalFixture\Contracts\EnumToggle;
use PestFormalFixture\Contracts\Mode;

use function Pest\Formal\contract;

require_once __DIR__ . '/../../fixtures/contracts/ContractMethods.php';
require_once __DIR__ . '/../../fixtures/contracts/CheckContractMethods.php';

beforeEach(function (): void {
    ContractRegistry::resetDefault();
});

function contractFixtureFile(): string
{
    return realpath(__DIR__ . '/../../fixtures/contracts/ContractMethods.php') ?: __DIR__ . '/../../fixtures/contracts/ContractMethods.php';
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

it('discovers attributes and resolves parameters and result calls with source spans', function (): void {
    $contract = (new MethodContractDiscovery())->discover(SubtractionAttributes::class, 'sub');

    expect($contract->target())->toBe(SubtractionAttributes::class . '::sub');
    expect($contract->source->file)->toBe(contractFixtureFile());
    expect($contract->source->span->file)->toBe(contractFixtureFile());
    expect($contract->source->span->startLine)->toBeGreaterThan(0);

    expect(array_map(static fn($parameter): string => $parameter->name, $contract->parameters))->toBe(['a', 'b']);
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
    expect($contract->ensures[0]->format())->toBe('(sub($a, $b) === ($a - $b))');
    expect($contract->ensures[0]->expression)->toBeInstanceOf(BinaryExpression::class);
    $resultExpression = $contract->ensures[0]->expression instanceof BinaryExpression ? $contract->ensures[0]->expression->left : null;
    expect($resultExpression)->toBeInstanceOf(ResultExpression::class);
    expect($resultExpression instanceof ResultExpression ? $resultExpression->formatDeclaration() : null)->toBe('sub($a, $b)');
    expect($contract->ensures[0]->span->startLine)->toBe($contract->source->span->startLine + 1);

    $references = contractVariableReferences($contract->ensures[0]->expression);
    expect(array_map(static fn(VariableReference $reference): string => $reference->name, $references))
        ->toBe(['a', 'b']);

    foreach ($references as $reference) {
        expect($reference->span)->not->toBeNull();
        expect($reference->span?->file)->toBe(contractFixtureFile());
        expect($reference->span?->startLine)->toBe($contract->source->span->startLine + 1);
    }

    expect($contract->hasDeclarations())->toBeTrue();
    expect($contract->describe())->toContain('Method: ' . SubtractionAttributes::class . '::sub');
    expect($contract->describe())->toContain('Requires:')->toContain('Ensures:');
});

it('matches contract attribute class and member names case-insensitively', function (): void {
    $contract = (new MethodContractDiscovery())->discover(LowercaseAttributeContract::class, 'positive');

    expect($contract->hasDeclarations())->toBeTrue();
    expect($contract->sources)->toBe([ContractSource::Attribute]);
    expect($contract->requires)->toHaveCount(1);
    expect($contract->requires[0]->format())->toBe('(0 <= $a)');
    expect($contract->requires[0]->span->file)->toBe(contractFixtureFile());
});

it('collapses duplicate identical clauses within and across declaration sources', function (): void {
    $discovery = new MethodContractDiscovery();
    $attributesOnly = $discovery->discover(DuplicateSubtractionAttributes::class, 'sub');

    expect($attributesOnly->sources)->toBe([ContractSource::Attribute]);
    expect($attributesOnly->requires)->toHaveCount(1);
    expect($attributesOnly->ensures)->toHaveCount(1);
    expect($attributesOnly->requires[0]->format())->toBe('(0 <= $b)');

    contract(DuplicateSubtractionAttributes::class, 'sub')
        ->requires(fn($a, $b) => 0 <= $b)
        ->requires(fn($a, $b) => 0 <= $b)
        ->ensures(fn($r, $a, $b) => $r === $a - $b);

    $merged = $discovery->discover(DuplicateSubtractionAttributes::class, 'sub');
    expect($merged->sources)->toBe([ContractSource::Pest, ContractSource::Attribute]);
    expect($merged->requires)->toHaveCount(1);
    expect($merged->ensures)->toHaveCount(1);
    expect($merged->equalsSemantically($attributesOnly))->toBeTrue();
    expect($merged->fingerprint())->toBe($attributesOnly->fingerprint());
});

it('produces the same contract representation for equivalent Pest and attribute declarations', function (): void {
    $discovery = new MethodContractDiscovery();
    $attributeOnly = $discovery->discover(SubtractionAttributes::class, 'sub');

    $pest = contract(SubtractionAttributes::class, 'sub')
        ->requires(fn($a, $b) => 0 <= $b)
        ->ensures(fn($r, $a, $b) => $r === $a - $b);
    $combined = $pest->discover();

    expect($combined->equalsSemantically($attributeOnly))->toBeTrue();
    expect($combined->fingerprint())->toBe($attributeOnly->fingerprint());
    expect($combined->sources)->toBe([ContractSource::Pest, ContractSource::Attribute]);
    expect(array_map(static fn($clause): string => $clause->canonical(), $combined->requires))
        ->toBe(array_map(static fn($clause): string => $clause->canonical(), $attributeOnly->requires));
    expect(array_map(static fn($clause): string => $clause->canonical(), $combined->ensures))
        ->toBe(array_map(static fn($clause): string => $clause->canonical(), $attributeOnly->ensures));
    expect($combined->requires[0]->source)->toBe(ContractSource::Pest);
    expect($combined->requires[0]->span->file)->toBe(__FILE__);
});

it('rejects conflicting Pest and attribute declarations with both locations', function (): void {
    contract(ConflictingSubtraction::class, 'sub')
        ->requires(fn($a, $b) => 0 <= $b)
        ->ensures(fn($r, $a, $b) => $r === $a + $b);

    try {
        (new MethodContractDiscovery())->discover(ConflictingSubtraction::class, 'sub');
        $this->fail('Expected a conflicting contract exception.');
    } catch (ConflictingContractDeclaration $exception) {
        expect($exception->getMessage())->toContain('Conflicting ensures declarations');
        expect($exception->getMessage())->toContain(ConflictingSubtraction::class . '::sub');
        expect($exception->kind)->toBe(ContractClauseKind::Ensures);
        expect($exception->pestClauses)->toHaveCount(1);
        expect($exception->attributeClauses)->toHaveCount(1);
        expect($exception->pestClauses[0]->span->file)->toBe(__FILE__);
        expect($exception->attributeClauses[0]->span->file)->toBe(contractFixtureFile());
        expect($exception->describe())->toContain('Pest declarations:')->toContain('Attribute declarations:');
    }
});

it('keeps attributes optional and supports the model-only contract path', function (): void {
    $contract = (new MethodContractDiscovery())->discover(NoAttributes::class, 'identity');

    expect($contract->hasDeclarations())->toBeFalse();
    expect($contract->isModelOnly())->toBeTrue();
    expect($contract->requires)->toBe([]);
    expect($contract->ensures)->toBe([]);
    expect($contract->sources)->toBe([]);
    expect($contract->fingerprint())->toMatch('/^[0-9a-f]{64}$/');
    expect($contract->describe())->toContain('model-only path');

    $boolContract = (new MethodContractDiscovery())->discover(BooleanContract::class, 'copyFlag');
    expect($boolContract->parameters[0]->type)->toBe(ExpressionType::Boolean);
    expect($boolContract->result->type)->toBe(ExpressionType::Boolean);
    expect($boolContract->requires[0]->format())->toBe('$flag');
    expect($boolContract->ensures[0]->format())->toBe('(copyFlag($flag) && $flag)');

    $documentation = (string) file_get_contents(Tools::root() . '/docs/contracts.md');
    expect($documentation)->toContain('Requires');
    expect($documentation)->toContain('Ensures');
    expect($documentation)->toContain('model-only');
    expect($documentation)->toContain('ADR 0001');
    expect($documentation)->toContain('no-go');
    expect($documentation)->toContain('Attributes are optional');
});

it('rejects invalid contract references and unsupported method types with source locations', function (string $class, string $method, string $message): void {
    try {
        (new MethodContractDiscovery())->discover($class, $method);
        $this->fail('Expected a parse exception.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())->toContain($message);
        expect($exception->getMessage())->toContain(contractFixtureFile() . ':');
        expect($exception->span)->not->toBeNull();
        expect($exception->span?->file)->toBe(contractFixtureFile());
        expect($exception->span?->startLine)->toBeGreaterThan(0);
    }
})->with([
    [UnsupportedType::class, 'name', 'only int, bool and finite enum types are supported'],
    [UnknownAttributeReference::class, 'sub', 'Unknown variable $missing'],
]);


it('allows a parameter named result and treats $result in conditions as that parameter only', function (): void {
    ContractRegistry::resetDefault();
    $attribute = (new MethodContractDiscovery())->discover(ReservedResult::class, 'sub');

    expect($attribute->parameters[0]->name)->toBe('result');
    expect($attribute->requires[0]->format())->toBe('(0 <= $result)');
    expect($attribute->ensures[0]->format())->toBe('(sub($result) === $result)');
    expect($attribute->ensures[0]->canonical())->toBe('(=== result:integer var:result:integer)');

    ContractRegistry::resetDefault();
    $closure = contract(ReservedResult::class, 'sub')
        ->requires(fn($result) => 0 <= $result)
        ->ensures(fn($r, $result) => $r === $result)
        ->discover();

    expect($closure->fingerprint())->toBe($attribute->fingerprint());
    expect($closure->equalsSemantically($attribute))->toBeTrue();
});

it('uses the Ensures closure first parameter as the result under any unused name', function (): void {
    ContractRegistry::resetDefault();
    $attribute = (new MethodContractDiscovery())->discover(SubtractionAttributes::class, 'sub');

    foreach (['r', 'value', 'out'] as $name) {
        ContractRegistry::resetDefault();
        $closure = contract(SubtractionAttributes::class, 'sub')
            ->requires(fn($a, $b) => 0 <= $b);
        $closure->ensures(match ($name) {
            'r' => fn($r, $a, $b) => $r === $a - $b,
            'value' => fn($value, $a, $b) => $value === $a - $b,
            default => fn($out, $a, $b) => $out === $a - $b,
        });
        $discovered = $closure->discover();

        expect($discovered->fingerprint())->toBe($attribute->fingerprint(), $name);
        expect($discovered->ensures[0]->format())->toBe('(sub($a, $b) === ($a - $b))');
    }
});

it('refuses unknown or method-parameter closure names instead of treating them as the result', function (string $case, string $message): void {
    ContractRegistry::resetDefault();
    $pending = contract(SubtractionAttributes::class, 'sub');

    if ($case === 'typo') {
        $pending->ensures(fn($r, $a, $typo) => $r === $a);
    } elseif ($case === 'method-parameter-first') {
        $pending->ensures(fn($a, $b) => $a === $b);
    } elseif ($case === 'unknown-second') {
        $pending->ensures(fn($r, $a2) => $r === $a2);
    } else {
        $pending->requires(fn($a, $b, $extra) => $a === $b);
    }

    try {
        $pending->discover();
        $this->fail('Expected a parse exception.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())->toContain($message);
        expect($exception->span?->file)->toBe(__FILE__);
    }
})->with([
    ['typo', 'Unknown parameter $typo'],
    ['method-parameter-first', 'first Ensures closure parameter is the contract result'],
    ['unknown-second', 'Unknown parameter $a2'],
    ['requires-unknown', 'Unknown parameter $extra'],
]);

it('refuses calls in Requires and Ensures with foreign names or malformed argument lists', function (string $class, string $method, string $message): void {
    try {
        (new MethodContractDiscovery())->discover($class, $method);
        $this->fail('Expected a parse exception.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())->toContain($message);
        expect($exception->getMessage())->toContain(contractFixtureFile() . ':');
        expect($exception->span?->file)->toBe(contractFixtureFile());
    }
})->with([
    'rename diagnostic gives both names' => [ForeignCallContract::class, 'subtract', 'the contract calls sub, the method is subtract'],
    'PHP function call refused' => [CountCallContract::class, 'sub', 'cannot call count()'],
    'requires call refused' => [RequiresCallContract::class, 'sub', 'there is no result yet'],
    'missing argument refused' => [MissingArgumentCallContract::class, 'sub', 'with 1 argument(s), but sub() expects 2'],
    'wrong argument type refused' => [WrongArgumentTypeContract::class, 'sub', 'Argument 2 of sub() call must have type boolean; got integer'],
]);

it('accepts other-argument Ensures calls, nested calls and closure equivalence', function (): void {
    $reordered = (new MethodContractDiscovery())->discover(OtherArgumentsContract::class, 'sub');
    $expression = $reordered->ensures[0]->expression;

    expect($reordered->ensures[0]->format())->toBe('(sub($b, $a) === ($a - $b))');
    expect($expression)->toBeInstanceOf(BinaryExpression::class);
    expect($expression instanceof BinaryExpression ? $expression->left : null)
        ->toBeInstanceOf(\Pest\Formal\Expression\MethodCallExpression::class);

    $nested = (new MethodContractDiscovery())->discover(NestedCallContract::class, 'normalize');
    $nestedExpression = $nested->ensures[0]->expression;
    expect($nested->ensures[0]->format())->toBe('(normalize(normalize($x)) === normalize($x))');
    expect($nestedExpression)->toBeInstanceOf(BinaryExpression::class);
    $outer = $nestedExpression instanceof BinaryExpression ? $nestedExpression->left : null;
    $right = $nestedExpression instanceof BinaryExpression ? $nestedExpression->right : null;
    expect($outer)->toBeInstanceOf(\Pest\Formal\Expression\MethodCallExpression::class);
    expect($outer instanceof \Pest\Formal\Expression\MethodCallExpression ? $outer->arguments[0] : null)
        ->toBeInstanceOf(ResultExpression::class);
    expect($right)->toBeInstanceOf(ResultExpression::class);

    ContractRegistry::resetDefault();
    $closure = contract(NestedCallContract::class, 'normalize')
        ->ensures(fn($r, $x) => normalize(normalize($x)) === $r)
        ->discover();
    expect($closure->fingerprint())->toBe($nested->fingerprint());
    expect($closure->ensures[0]->canonical())->toBe($nested->ensures[0]->canonical());
});

it('discovers enum parameter and result types with strict case identity', function (): void {
    $contract = (new MethodContractDiscovery())->discover(EnumToggle::class, 'toggle');

    expect($contract->parameters[0]->type)->toBe(ExpressionType::Enum);
    expect($contract->parameters[0]->enumClass)->toBe(Mode::class);
    expect($contract->result->type)->toBe(ExpressionType::Enum);
    expect($contract->result->enumClass)->toBe(Mode::class);
    expect($contract->ensures[0]->format())->toBe('(toggle($mode) !== $mode)');
    expect($contract->fingerprint())->toMatch('/^[0-9a-f]{64}$/');

    ContractRegistry::resetDefault();
    $closure = contract(EnumToggle::class, 'toggle')
        ->ensures(fn($r, $mode) => $r !== $mode)
        ->discover();
    expect($closure->fingerprint())->toBe($contract->fingerprint());
    expect($closure->ensures[0]->format())->toBe('(toggle($mode) !== $mode)');
});

it('refuses a method call inside a Requires closure with the same clear diagnostic', function (): void {
    ContractRegistry::resetDefault();

    try {
        contract(SubtractionAttributes::class, 'sub')
            ->requires(fn($a, $b) => sub($a, $b) >= 0)
            ->discover();
        $this->fail('Expected a parse exception.');
    } catch (ParseException $exception) {
        expect($exception->getMessage())->toContain('Contract Requires for sub cannot call sub()')
            ->toContain('there is no result yet');
    }
});

it('keeps result-independent model properties coherent when a contract parameter is named result', function (): void {
    $contract = (new MethodContractDiscovery())->discover(ResultParameterIndependentContract::class, 'sub');
    $property = (new \Pest\Formal\Dsl\PropertyParser())->parse(
        'result parameter bound independently',
        [
            new \Pest\Formal\Expression\VariableBinding('result', ExpressionType::Integer),
            new \Pest\Formal\Expression\VariableBinding('b', ExpressionType::Integer),
        ],
        fn($result, $b) => 0 <= $result,
        fn($result, $b) => 0 <= $result,
    );
    $verification = new \Pest\Formal\Verification\VerificationResult(
        status: \Pest\Formal\Verification\VerificationStatus::ProofFailed,
        module: 'GeneratedObligation',
        declaration: 'PestFormalGenerated.obligation_failed',
        message: 'Lean could not prove the generated obligation.',
    );
    $evidence = (new \Pest\Formal\Report\ContractEvidenceReporter())->modelProof($contract, $property, $verification);

    expect($evidence->details['correspondenceProblem'])->toBeNull();
    expect($evidence->details['resultConstrained'])->toBeFalse();
});
