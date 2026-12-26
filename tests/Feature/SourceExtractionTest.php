<?php

declare(strict_types=1);

use Pest\Formal\Contract\ContractSource;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\ExpressionFormatter;
use Pest\Formal\Source\ExtractionStatus;
use Pest\Formal\Source\MethodSource;
use Pest\Formal\Source\ModelAdapterException;
use Pest\Formal\Source\SourceTranslationAssessment;
use Pest\Formal\Source\StraightLineMethodExtractor;
use Pest\Formal\Source\SubtractionModelAdapter;
use Pest\Formal\Source\UnsupportedSourceException;
use Pest\Formal\Tests\Support\Tools;
use PestFormalFixture\Extraction\ControlFlowMethod;
use PestFormalFixture\Extraction\DynamicCallMethod;
use PestFormalFixture\Extraction\NotFinalClass;
use PestFormalFixture\Extraction\PureSubtraction;
use PestFormalFixture\Extraction\ReturnTypeMismatchMethod;
use PestFormalFixture\Extraction\SideEffectMethod;
use PestFormalFixture\Extraction\UnsupportedExpressionMethod;
use PestFormalFixture\Extraction\UnsupportedSignatureMethod;
use PestFormalFixture\ExtractionNoStrict\NoStrict;
use PestFormalFixture\PhpSemantics\AverageCalculation;
use PestFormalFixture\PhpSemantics\SubtractionMethod;

require_once __DIR__ . '/../../fixtures/source-extraction/ExtractionMethods.php';
require_once __DIR__ . '/../../fixtures/source-extraction/NoStrictMethods.php';
require_once __DIR__ . '/../../fixtures/php-semantics/src/ArithmeticMethods.php';

function extractionFixtureFile(): string
{
    return realpath(__DIR__ . '/../../fixtures/source-extraction/ExtractionMethods.php') ?: __DIR__ . '/../../fixtures/source-extraction/ExtractionMethods.php';
}

function extractionLineContaining(string $needle): int
{
    $lines = file(extractionFixtureFile(), FILE_IGNORE_NEW_LINES);

    if ($lines === false) {
        throw new RuntimeException('Unable to read extraction fixture.');
    }

    foreach ($lines as $index => $line) {
        if (str_contains($line, $needle)) {
            return $index + 1;
        }
    }

    throw new RuntimeException("Line not found in extraction fixture: {$needle}");
}

it('extracts a typed straight-line subtraction method as experimental prototype data', function (): void {
    $assessment = SourceTranslationAssessment::current();
    expect($assessment->isApproved())->toBeFalse();

    $extraction = (new StraightLineMethodExtractor())->extract(PureSubtraction::class, 'sub');

    expect($extraction->status)->toBe(ExtractionStatus::Extracted);
    expect($extraction->isExtracted())->toBeTrue();
    expect($extraction->isRejected())->toBeFalse();
    expect($extraction->translationApproved)->toBeFalse();
    expect($extraction->isProofEligible())->toBeFalse();
    expect($extraction->isExperimental())->toBeTrue();
    expect($extraction->expression)->not->toBeNull();
    expect(ExpressionFormatter::format($extraction->expression))->toBe('($a - $b)');
    expect($extraction->source->className)->toBe(PureSubtraction::class);
    expect($extraction->source->methodName)->toBe('sub');
    expect($extraction->source->file)->toBe(extractionFixtureFile());
    expect($extraction->source->fileHash)->toMatch('/^[0-9a-f]{64}$/');
    expect($extraction->source->signature)->toContain('function sub(int $a, int $b): int');
    expect($extraction->source->signatureHash)->toMatch('/^[0-9a-f]{64}$/');
    expect($extraction->source->bodyHash)->toMatch('/^[0-9a-f]{64}$/');
    expect($extraction->source->fingerprint)->toMatch('/^[0-9a-f]{64}$/');
    expect($extraction->expression?->span()?->file)->toBe(extractionFixtureFile());
    expect($extraction->expression?->span()?->startLine)->toBe(extractionLineContaining('return $a - $b;'));
    expect(array_map(static fn($binding): string => $binding->name . ':' . $binding->type->value, $extraction->bindings))
        ->toBe(['a:integer', 'b:integer']);
    expect($extraction->describe())->toContain('Translation: experimental');
    expect($extraction->describe())->toContain('no_go in ADR 0001');
    expect($extraction->describe())->toContain('Expression: ($a - $b)');

    $boolean = (new StraightLineMethodExtractor())->extract(PureSubtraction::class, 'isOrdered');
    expect($boolean->isExtracted())->toBeTrue();
    expect($boolean->bindings[0]->type)->toBe(ExpressionType::Integer);
    expect($boolean->expression?->type())->toBe(ExpressionType::Boolean);
    expect(ExpressionFormatter::format($boolean->expression))->toBe('($a <= $b)');
});

it('rejects extracted expressions whose type does not match the declared return type', function (): void {
    foreach ([
        ['intReturnsBool', 'return $a <= 5;', 'boolean', 'integer'],
        ['boolReturnsInt', 'return $a + 100;', 'integer', 'boolean'],
        ['intReturnsEnum', 'return ExtractedMode::Only;', 'enum', 'integer'],
    ] as [$method, $needle, $expressionType, $returnType]) {
        $extraction = (new StraightLineMethodExtractor())->extract(ReturnTypeMismatchMethod::class, $method);

        expect($extraction->isRejected())->toBeTrue($method);
        expect($extraction->isExtracted())->toBeFalse($method);
        expect($extraction->rejection?->code)->toBe('unsupported_return_type', $method);
        expect($extraction->rejection?->span->file)->toBe(extractionFixtureFile());
        expect($extraction->rejection?->span->startLine)->toBe(extractionLineContaining($needle));
        expect($extraction->rejection?->reason)
            ->toContain("type {$expressionType}")
            ->toContain("return type {$returnType}");
    }

    expect((new StraightLineMethodExtractor())->extract(PureSubtraction::class, 'sub')->isExtracted())->toBeTrue();
    expect((new StraightLineMethodExtractor())->extract(PureSubtraction::class, 'isOrdered')->isExtracted())->toBeTrue();
});

it('rejects side effects, dynamic calls and control flow with exact source line numbers', function (string $class, string $method, string $code, string $needle): void {
    $extraction = (new StraightLineMethodExtractor())->extract($class, $method);

    expect($extraction->isRejected())->toBeTrue();
    expect($extraction->isExtracted())->toBeFalse();
    expect($extraction->isProofEligible())->toBeFalse();
    expect($extraction->expression)->toBeNull();
    expect($extraction->rejection)->not->toBeNull();
    expect($extraction->rejection?->code)->toBe($code);
    expect($extraction->rejection?->span->file)->toBe(extractionFixtureFile());
    expect($extraction->rejection?->span->startLine)->toBe(extractionLineContaining($needle));
    $rejection = $extraction->rejection;
    expect($rejection)->not->toBeNull();
    $described = $rejection->describe();
    $needleText = extractionFixtureFile() . ':' . extractionLineContaining($needle) . ':';
    expect($described)->toContain($needleText);
})->with([
    'statement mutation' => [SideEffectMethod::class, 'mutationStatement', 'side_effect', '$a++;'],
    'expression mutation' => [SideEffectMethod::class, 'mutationExpression', 'side_effect', 'return $a++;'],
    'dynamic call' => [DynamicCallMethod::class, 'invoke', 'dynamic_call', 'return $a($a);'],
    'method call' => [DynamicCallMethod::class, 'helperCall', 'unsupported_call', 'return $this->helper($a);'],
    'if control flow' => [ControlFlowMethod::class, 'branch', 'unsupported_control_flow', 'if ($a > $b)'],
    'while control flow' => [ControlFlowMethod::class, 'loop', 'unsupported_control_flow', 'while ($a > 0)'],
    'match expression' => [ControlFlowMethod::class, 'matchExpr', 'unsupported_control_flow', 'return match ($a)'],
    'loose comparison' => [UnsupportedExpressionMethod::class, 'loose', 'unsupported_expression', 'return $a == $b;'],
    'cast' => [UnsupportedExpressionMethod::class, 'cast', 'unsupported_expression', 'return (int) $a;'],
    'property access' => [UnsupportedExpressionMethod::class, 'propertyAccess', 'unsupported_expression', 'return $this->value;'],
    'multiplication' => [UnsupportedExpressionMethod::class, 'product', 'unsupported_expression', 'return $a * $b;'],
    'unsupported parameter type' => [UnsupportedSignatureMethod::class, 'badType', 'unsupported_signature', 'public function badType(string $a): int'],
    'missing return type' => [UnsupportedSignatureMethod::class, 'noReturnType', 'unsupported_signature', 'public function noReturnType(int $a)'],
    'default parameter' => [UnsupportedSignatureMethod::class, 'defaultParam', 'unsupported_signature', 'public function defaultParam(int $a = 1): int'],
    'non-final class' => [NotFinalClass::class, 'sub', 'non_final_class', 'class NotFinalClass'],
]);

it('rejects missing strict_types and throws a located unsupported exception on demand', function (): void {
    $extraction = (new StraightLineMethodExtractor())->extract(NoStrict::class, 'sub');
    $noStrictFile = realpath(__DIR__ . '/../../fixtures/source-extraction/NoStrictMethods.php') ?: __DIR__ . '/../../fixtures/source-extraction/NoStrictMethods.php';

    expect($extraction->isRejected())->toBeTrue();
    expect($extraction->rejection?->code)->toBe('missing_strict_types');
    expect($extraction->rejection?->span->file)->toBe($noStrictFile);
    expect($extraction->rejection?->span->startLine)->toBe(1);
    expect($extraction->rejection?->reason)->toContain('declare(strict_types=1)');

    try {
        (new StraightLineMethodExtractor())->extractOrThrow(SideEffectMethod::class, 'mutationStatement');
        $this->fail('Expected unsupported source exception.');
    } catch (UnsupportedSourceException $exception) {
        expect($exception->rejection->code)->toBe('side_effect');
        expect($exception->rejection->span->startLine)->toBe(extractionLineContaining('$a++;'));
        expect($exception->getMessage())->toContain(extractionFixtureFile() . ':' . $exception->rejection->span->startLine);
    }
});

it('records file identity, signature and body changes as method fingerprints change', function (): void {
    $directory = Tools::buildDirectory('source-method-change');
    $file = $directory . '/MutableSubtraction.php';
    $initial = <<<'PHP'
<?php

declare(strict_types=1);

namespace PestFormalFixture\ExtractionChange;

final class MutableSubtraction
{
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}
PHP;
    file_put_contents($file, $initial . "\n");
    require_once $file;

    $first = MethodSource::resolve(\PestFormalFixture\ExtractionChange\MutableSubtraction::class, 'sub');
    $unchanged = MethodSource::resolve(\PestFormalFixture\ExtractionChange\MutableSubtraction::class, 'sub');
    expect($first->changesFrom($unchanged)->hasChanged())->toBeFalse();
    expect($first->fileIdentity())->toBe($unchanged->fileIdentity());

    $mutatedBody = str_replace('return $a - $b;', 'return $a + $b;', $initial);
    file_put_contents($file, $mutatedBody . "\n");
    $bodyChanged = MethodSource::resolve(\PestFormalFixture\ExtractionChange\MutableSubtraction::class, 'sub');
    $bodyChange = $bodyChanged->changesFrom($first);

    expect($bodyChange->fileChanged)->toBeTrue();
    expect($bodyChange->signatureChanged)->toBeFalse();
    expect($bodyChange->bodyChanged)->toBeTrue();
    expect($bodyChange->fingerprintChanged)->toBeTrue();
    expect($bodyChange->hasChanged())->toBeTrue();
    expect($bodyChanged->signatureHash)->toBe($first->signatureHash);
    expect($bodyChanged->bodyHash)->not->toBe($first->bodyHash);
    expect($bodyChanged->fingerprint)->not->toBe($first->fingerprint);
    expect($bodyChange->describe())->toContain('bodyChanged=yes')->toContain('signatureChanged=no');

    $extraction = (new StraightLineMethodExtractor())->extract(
        \PestFormalFixture\ExtractionChange\MutableSubtraction::class,
        'sub',
        $first,
    );
    expect($extraction->isExtracted())->toBeTrue();
    expect(ExpressionFormatter::format($extraction->expression))->toBe('($a + $b)');
    expect($extraction->change?->bodyChanged)->toBeTrue();
    expect($extraction->describe())->toContain('Source change:')->toContain('bodyChanged=yes');

    $mutatedSignature = str_replace('sub(int $a, int $b): int', 'sub(int $a, int $b, int $c = 0): int', $initial);
    file_put_contents($file, $mutatedSignature . "\n");
    $signatureChanged = MethodSource::resolve(\PestFormalFixture\ExtractionChange\MutableSubtraction::class, 'sub');
    $signatureChange = $signatureChanged->changesFrom($first);

    expect($signatureChange->signatureChanged)->toBeTrue();
    expect($signatureChange->bodyChanged)->toBeFalse();
    expect($signatureChanged->signatureHash)->not->toBe($first->signatureHash);
    expect($signatureChanged->bodyHash)->toBe($first->bodyHash);
    expect($signatureChanged->fingerprint)->not->toBe($first->fingerprint);
});

it('provides an explicit typed subtraction model adapter instead of an approved translator', function (): void {
    $source = MethodSource::resolve(SubtractionMethod::class, 'sub');
    $adapter = new SubtractionModelAdapter();
    $contract = $adapter->adapt($source);

    expect($contract->sources)->toBe([ContractSource::ModelAdapter]);
    expect($contract->target())->toBe(SubtractionMethod::class . '::sub');
    expect($contract->fingerprint())->toMatch('/^[0-9a-f]{64}$/');
    expect(array_map(static fn($parameter): string => $parameter->name, $contract->parameters))->toBe(['a', 'b']);
    expect($contract->requires[0]->format())->toBe('(0 <= $b)');
    expect($contract->ensures[0]->format())->toBe('($this->sub($a, $b) === ($a - $b))');
    expect($contract->requires[0]->source)->toBe(ContractSource::ModelAdapter);
    expect($contract->requires[0]->span->file)->toBe(realpath(__DIR__ . '/../../src/Source/SubtractionModelAdapter.php'));
    expect($contract->describe())->toContain('model_adapter');

    $directory = Tools::buildDirectory('source-method-change');
    $file = $directory . '/MutableSubtraction.php';
    $initial = <<<'PHP'
<?php

declare(strict_types=1);

namespace PestFormalFixture\ExtractionChange;

final class MutableSubtraction
{
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}
PHP;
    file_put_contents($file, $initial . "\n");

    if (! class_exists(\PestFormalFixture\ExtractionChange\MutableSubtraction::class)) {
        require_once $file;
    }

    $firstSource = MethodSource::resolve(\PestFormalFixture\ExtractionChange\MutableSubtraction::class, 'sub');
    file_put_contents($file, str_replace('return $a - $b;', 'return $a + $b;', $initial) . "\n");
    $changedSource = MethodSource::resolve(\PestFormalFixture\ExtractionChange\MutableSubtraction::class, 'sub');
    $firstContract = $adapter->adapt($firstSource);
    $changedContract = $adapter->adapt($changedSource);

    expect($firstSource->changesFrom($changedSource)->bodyChanged)->toBeTrue();
    expect($changedContract->fingerprint())->toBe($firstContract->fingerprint());
    expect($changedContract->source->fingerprint)->not->toBe($firstContract->source->fingerprint);

    file_put_contents($file, str_replace('sub(int $a, int $b): int', 'sub(int $a, int $b, int $c = 0): int', $initial) . "\n");
    expect(fn() => $adapter->adapt($firstSource))->toThrow(ModelAdapterException::class, 'signature changed');

    $average = MethodSource::resolve(AverageCalculation::class, 'average');
    expect(fn() => $adapter->adapt($average))->toThrow(ModelAdapterException::class, 'only adapts a method named sub');
});
