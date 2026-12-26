<?php

declare(strict_types=1);

use Pest\Formal\Contract\ContractCheckDefinition;
use Pest\Formal\Contract\ContractChecker;
use Pest\Formal\Contract\ContractCheckRefused;
use Pest\Formal\Contract\ContractInputGenerator;
use Pest\Formal\Contract\MethodContractDiscovery;
use Pest\Formal\Counterexample\MinimizationResult;
use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\MethodCallExpression;
use Pest\Formal\Expression\ResultExpression;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Report\ContractCheckFailed;
use Pest\Formal\Report\ContractEvidenceKind;
use Pest\Formal\Report\ContractEvidenceReporter;
use Pest\Formal\Report\ContractReport;
use Pest\Formal\Semantics\DeclaredSemantics;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Verification\VerificationResult;
use Pest\Formal\Verification\VerificationStatus;
use PestFormalFixture\Contracts\BoundedAddition;
use PestFormalFixture\Contracts\BoundaryWrong;
use PestFormalFixture\Contracts\Direction;
use PestFormalFixture\Contracts\EnumDirectionFlip;
use PestFormalFixture\Contracts\EnumToggle;
use PestFormalFixture\Contracts\FeeMonotonic;
use PestFormalFixture\Contracts\ImpossibleRequires;
use PestFormalFixture\Contracts\MissingEnsures;
use PestFormalFixture\Contracts\Mode;
use PestFormalFixture\Contracts\NestedNormalize;
use PestFormalFixture\Contracts\NoParameterMethod;
use PestFormalFixture\Contracts\NonCommutativeSubtraction;
use PestFormalFixture\Contracts\ReservedCheckResult;
use PestFormalFixture\Contracts\ShrinkableWrong;
use PestFormalFixture\Contracts\StaticFeeMonotonic;
use PestFormalFixture\Contracts\SafeIdentity;
use PestFormalFixture\Contracts\ThrowingMethod;
use PestFormalFixture\Contracts\WrongAddition;
use PestFormalFixture\Contracts\WrongEnumPick;

require_once __DIR__ . '/../../fixtures/contracts/CheckContractMethods.php';

function checkContractFixtureFile(): string
{
    return realpath(__DIR__ . '/../../fixtures/contracts/CheckContractMethods.php')
        ?: __DIR__ . '/../../fixtures/contracts/CheckContractMethods.php';
}

it('checks a correct method with generated boundary inputs and counts as sampled evidence', function (): void {
    $checker = new ContractChecker();
    $result = $checker->check(SafeIdentity::class, 'identity', seed: 7);

    expect($result->isSuccessful())->toBeTrue($result->describe());
    expect($result->seed)->toBe(7);
    expect($result->generatedInputs)->toBeGreaterThan(0);
    expect($result->inputCount)->toBe($result->generatedInputs);
    expect($result->minimization)->toBeNull();
    expect($result->evidence->kind)->toBe(ContractEvidenceKind::SampledPhpCheck);
    expect($result->evidence->status)->toBe(VerificationOutcomeStatus::Unknown);
    expect($result->evidence->details['checkedSamples'])->toBe($result->inputCount);
    expect($result->evidence->details['failedSamples'])->toBe(0);
    expect($result->evidence->details['seed'])->toBe(7);
    expect($result->describe())->toContain('Sampled PHP check passed')
        ->toContain('this is a test, not a proof')
        ->toContain('Seed: 7')
        ->toContain('Inputs: ' . $result->inputCount);

    $report = (new ContractReport($result->contract))->add($result->evidence);
    expect($report->isSuccessful())->toBeTrue();
    expect($report->evidenceOf(ContractEvidenceKind::SampledPhpCheck))->toHaveCount(1);

    $inputGenerator = new ContractInputGenerator();
    $inputs = $inputGenerator->generate($result->contract, seed: 7);
    $values = array_map(static fn(array $assignment): int => $assignment['x'], $inputs);

    expect($values)->toContain(0, 1, -1, PHP_INT_MIN, PHP_INT_MAX);
});

it('includes Requires literals and bounds in generated inputs and filters invalid values', function (): void {
    $contract = (new MethodContractDiscovery())->discover(BoundedAddition::class, 'add');
    $inputs = (new ContractInputGenerator())->generate($contract, seed: 3);

    expect($inputs)->not->toBe([]);
    $left = array_map(static fn(array $assignment): int => $assignment['a'], $inputs);
    $right = array_map(static fn(array $assignment): int => $assignment['b'], $inputs);
    expect($left)->toContain(0, 10);
    expect($right)->toContain(0, 10);

    foreach ($inputs as $input) {
        expect($input['a'])->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(10);
        expect($input['b'])->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(10);
    }
});

it('reports a wrong method with minimized input, result, failed condition and source location', function (): void {
    $result = (new ContractChecker())->check(WrongAddition::class, 'add', seed: 11);

    expect($result->isSuccessful())->toBeFalse();
    expect($result->evidence->status)->toBe(VerificationOutcomeStatus::Refuted);
    expect($result->evidence->details['failure']['kind'])->toBe('postcondition');
    expect($result->evidence->details['failure']['assignments'])->toBe(['a' => 0, 'b' => 0]);
    expect($result->evidence->details['failure']['result'])->toBe('1');
    expect($result->evidence->details['failure']['clause'])->toBe('($this->add($a, $b) === ($a + $b))');
    expect($result->evidence->details['failure']['clauseLocation'])
        ->toContain(checkContractFixtureFile() . ':');
    expect($result->evidence->details['seed'])->toBe(11);
    expect($result->evidence->details['minimization'])->toBeArray();
    expect($result->minimization)->toBeInstanceOf(MinimizationResult::class);
    expect($result->describe())
        ->toContain('after shrinking the smallest failing input found')
        ->toContain('postcondition')
        ->toContain('$this->add($a, $b)')
        ->toContain('"a":0')
        ->toContain('"b":0')
        ->toContain('result 1')
        ->toContain('CheckContractMethods.php:')
        ->toContain('seed=11')
        ->toContain('not a proof');

    $report = (new ContractReport($result->contract))->add($result->evidence);
    expect($report->isSuccessful())->toBeFalse();
    expect(fn() => $report->assertPassed())->toThrow(ContractCheckFailed::class, 'postcondition');
    expect(fn() => $result->assertPassed())->toThrow(ContractCheckFailed::class, '$this->add($a, $b)');
});

it('finds and preserves a failure that only occurs at a boundary', function (): void {
    $contract = (new MethodContractDiscovery())->discover(BoundaryWrong::class, 'bump');
    $inputs = (new ContractInputGenerator())->generate($contract, seed: 5);
    expect(array_column($inputs, 'x'))->toContain(10);

    $result = (new ContractChecker())->check(BoundaryWrong::class, 'bump', seed: 5);

    expect($result->isSuccessful())->toBeFalse();
    expect($result->evidence->details['failure']['assignments'])->toBe(['x' => 10]);
    expect($result->evidence->details['failure']['result'])->toBe('10');
    expect($result->evidence->details['failure']['clause'])->toBe('($this->bump($x) === ($x + 1))');
    expect($result->minimization?->improved)->toBeFalse();
    expect($result->describe())->toContain('"x":10')
        ->toContain('result 10')
        ->toContain('CheckContractMethods.php:');
});

it('shrinks a failing input to the smallest input that still fails', function (): void {
    $result = (new ContractChecker())->check(ShrinkableWrong::class, 'shrink', seed: 2);

    expect($result->isSuccessful())->toBeFalse();
    expect($result->evidence->details['failure']['assignments'])->toBe(['x' => 51]);
    expect($result->evidence->details['failure']['result'])->toBe('0');
    expect($result->minimization?->improved)->toBeTrue();
    expect($result->minimization?->minimizedValues)->toBe(['x' => 51]);
    expect($result->describe())->toContain('"x":51')
        ->toContain('Minimization:');
});

it('checks contracts with a parameter named result and a no-parameter method', function (): void {
    $checker = new ContractChecker();

    $reserved = $checker->check(ReservedCheckResult::class, 'copy', seed: 1);
    expect($reserved->isSuccessful())->toBeTrue($reserved->describe());
    expect(array_column($reserved->evidence->details['discarded'] ?? [], 'arguments'))->toBe([]);

    $none = $checker->check(NoParameterMethod::class, 'constant', seed: 1);
    expect($none->isSuccessful())->toBeTrue($none->describe());
    expect($none->evidence->details['checkedSamples'])->toBe(1);
});

it('refuses a contract without Ensures', function (): void {
    expect(fn() => (new ContractChecker())->check(MissingEnsures::class, 'identity'))
        ->toThrow(ContractCheckRefused::class, 'no Ensures clause');
});

it('fails on too few inputs meeting Requires and never passes silently', function (): void {
    $result = (new ContractChecker())->check(ImpossibleRequires::class, 'impossible', seed: 4);

    expect($result->isSuccessful())->toBeFalse();
    expect($result->generatedInputs)->toBe(0);
    expect($result->inputCount)->toBe(0);
    expect($result->evidence->status)->toBe(VerificationOutcomeStatus::Unsupported);
    expect($result->evidence->details['checkedSamples'])->toBe(0);
    expect($result->evidence->details['seed'])->toBe(4);
    expect($result->evidence->summary)->toContain('Too few inputs satisfied')
        ->toContain('Requires')
        ->toContain('seed=4')
        ->toContain('not a proof');
    expect(fn() => $result->assertPassed())->toThrow(ContractCheckFailed::class, 'Too few inputs');
});

it('reports an exception as a failure and minimizes while preserving the exception failure', function (): void {
    $result = (new ContractChecker())->check(ThrowingMethod::class, 'boom', seed: 8);

    expect($result->isSuccessful())->toBeFalse();
    expect($result->evidence->details['failure']['kind'])->toBe('php_error');
    expect($result->evidence->details['failure']['assignments'])->toBe(['x' => 3]);
    expect($result->evidence->details['failure']['error'])->toContain('LogicException: boom at 3');
    expect($result->evidence->details['failure']['calls'][0]['call'])->toBe('$this->boom($x)');
    expect($result->evidence->details['failure']['calls'][0]['arguments'])->toBe(['3']);
    expect($result->evidence->details['failure']['calls'][0]['error'])->toContain('LogicException');
    expect($result->describe())->toContain('php_error')
        ->toContain('$this->boom($x)(3)')
        ->toContain('LogicException: boom at 3');
});

it('treats a wrong result type such as float after overflow as a failure', function (): void {
    $contract = (new MethodContractDiscovery())->discover(SafeIdentity::class, 'identity');
    $evidence = (new ContractEvidenceReporter())->sampledPhpCheck(
        $contract,
        function (int $x) {
            return $x + $x;
        },
        [['x' => PHP_INT_MAX]],
    );

    expect($evidence->status)->toBe(VerificationOutcomeStatus::Refuted);
    expect($evidence->details['failure']['kind'])->toBe('return_type');
    expect($evidence->details['failure']['problem'])->toContain('expected an int result, observed float');
    expect($evidence->details['failure']['calls'][0]['result'])->toContain('1.8446744073709552E+19');
    expect($evidence->status)->not->toBe(VerificationOutcomeStatus::Unknown);
    expect($evidence->isSuccessful())->toBeFalse();
    expect($evidence->summary)->toContain('return_type')
        ->toContain('not a proof');
});

it('checks enum parameters and results for unit and backed enums with strict case validation', function (): void {
    $checker = new ContractChecker();
    $passing = $checker->check(EnumToggle::class, 'toggle', seed: 1);
    expect($passing->isSuccessful())->toBeTrue($passing->describe());
    expect($passing->evidence->details['checkedSamples'])->toBe(2);

    $unit = $checker->check(EnumDirectionFlip::class, 'flip', seed: 1);
    expect($unit->isSuccessful())->toBeTrue($unit->describe());
    expect($unit->evidence->details['checkedSamples'])->toBe(2);

    $failing = $checker->check(WrongEnumPick::class, 'pick', seed: 1);
    expect($failing->isSuccessful())->toBeFalse();
    expect($failing->evidence->details['failure']['assignments'])
        ->toBe(['mode' => Mode::Slow::class . '::Slow']);
    expect($failing->evidence->details['failure']['result'])->toBe(Mode::Fast::class . '::Fast');
    expect($failing->describe())->toContain('Mode::Slow')
        ->toContain('Mode::Fast');

    $contract = (new MethodContractDiscovery())->discover(EnumToggle::class, 'toggle');
    expect(fn() => $checker->checkContract($contract, fn(Mode $mode): Mode => $mode === Mode::Fast ? Mode::Slow : Mode::Fast, extraInputs: [['mode' => 'fast']]))
        ->toThrow(InvalidArgumentException::class, 'strict case identity');
    expect(fn() => $checker->checkContract($contract, fn(Mode $mode): Mode => $mode, extraInputs: [['mode' => Direction::North]]))
        ->toThrow(InvalidArgumentException::class, 'must be a case of enum');

    $withExtra = $checker->checkContract(
        $contract,
        fn(Mode $mode): Mode => $mode === Mode::Fast ? Mode::Slow : Mode::Fast,
        seed: 2,
        extraInputs: [['mode' => Mode::Slow]],
    );
    expect($withExtra->isSuccessful())->toBeTrue($withExtra->describe());
    expect($withExtra->inputCount)->toBe($withExtra->generatedInputs + 1);
});

it('invokes other-argument calls again, shows every call on failure and discards inputs whose call arguments violate Requires', function (): void {
    $checker = new ContractChecker();
    $passing = $checker->check(FeeMonotonic::class, 'fee', seed: 7);

    expect($passing->isSuccessful())->toBeTrue($passing->describe());
    expect($passing->evidence->details['discardedSamples'])->toBe(1);
    expect($passing->evidence->details['discarded'][0]['assignments'])->toBe(['a' => 5]);
    expect($passing->evidence->details['discarded'][0]['call'])->toBe('$this->fee($a + 1)');
    expect($passing->evidence->details['discarded'][0]['arguments'])->toBe(['6']);
    expect($passing->evidence->details['discarded'][0]['violatedRequire'])->toBe('((0 <= $a) && ($a <= 5))');
    expect($passing->evidence->details['discarded'][0]['requireLocation'])
        ->toContain(checkContractFixtureFile() . ':');
    expect($passing->describe())->toContain('Discarded: 1')
        ->toContain('Discarded input:')
        ->toContain('$this->fee($a + 1)(6)')
        ->toContain('violated Requires')
        ->toContain('discarded=1');

    $failing = $checker->check(NonCommutativeSubtraction::class, 'commute', seed: 7);
    expect($failing->isSuccessful())->toBeFalse();
    $calls = $failing->evidence->details['failure']['calls'];
    expect($calls)->toHaveCount(2);
    expect($calls[0]['kind'])->toBe('result');
    expect($calls[0]['call'])->toBe('$this->commute($a, $b)');
    expect($calls[1]['kind'])->toBe('extra');
    expect($calls[1]['call'])->toBe('$this->commute($b, $a)');
    expect($calls[0]['arguments'])->toHaveCount(2);
    expect($calls[0])->toHaveKey('result');
    expect($calls[1])->toHaveKey('arguments');
    expect($calls[1])->toHaveKey('result');
    expect($failing->describe())
        ->toContain('result $this->commute($a, $b)')
        ->toContain('extra $this->commute($b, $a)')
        ->toContain('calls:');

    $static = $checker->check(StaticFeeMonotonic::class, 'fee', seed: 7);
    expect($static->isSuccessful())->toBeTrue($static->describe());
    expect($static->evidence->details['discardedSamples'])->toBe(1);
    expect($static->evidence->details['discarded'][0]['call'])->toBe('self::fee($a + 1)');
    expect($static->evidence->details['discarded'][0]['assignments'])->toBe(['a' => 5]);
});

it('evaluates nested extra calls at runtime without reinvoking the canonical result call', function (): void {
    $contract = (new MethodContractDiscovery())->discover(NestedNormalize::class, 'normalize');
    $calls = 0;
    $passing = (new ContractEvidenceReporter())->sampledPhpCheck(
        $contract,
        function (int $x) use (&$calls): int {
            $calls++;

            return $x < 0 ? -$x : $x;
        },
        [['x' => -5]],
    );

    expect($passing->isSuccessful())->toBeTrue($passing->describe());
    expect($calls)->toBe(2);
    expect($passing->details['checkedSamples'])->toBe(1);

    $calls = 0;
    $failing = (new ContractEvidenceReporter())->sampledPhpCheck(
        $contract,
        function (int $x) use (&$calls): int {
            $calls++;

            return $x + 1;
        },
        [['x' => 1]],
    );

    expect($failing->status)->toBe(VerificationOutcomeStatus::Refuted);
    expect($calls)->toBe(2);
    expect($failing->details['failure']['calls'])->toHaveCount(2);
    expect($failing->details['failure']['calls'][0]['kind'])->toBe('result');
    expect($failing->details['failure']['calls'][0]['call'])->toBe('$this->normalize($x)');
    expect($failing->details['failure']['calls'][0]['result'])->toBe('2');
    expect($failing->details['failure']['calls'][1]['kind'])->toBe('extra');
    expect($failing->details['failure']['calls'][1]['call'])->toBe('$this->normalize($this->normalize($x))');
    expect($failing->details['failure']['calls'][1]['arguments'])->toBe(['2']);
    expect($failing->details['failure']['calls'][1]['result'])->toBe('3');
});

it('refuses extra-call conditions in modelProof with a clear fail-closed diagnostic', function (): void {
    $contract = (new MethodContractDiscovery())->discover(FeeMonotonic::class, 'fee');
    $property = (new PropertyParser())->parse(
        'monotone fee model property',
        [
            new VariableBinding('a', ExpressionType::Integer),
            new VariableBinding('r', ExpressionType::Integer),
        ],
        fn($a, $r) => 0 <= $a && $a <= 5,
        fn($a, $r) => $r >= 0,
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
    expect($evidence->summary)->toContain('Model proof refused')
        ->toContain('no translation to Lean')
        ->toContain('$this->fee($a + 1)')
        ->toContain('sampled PHP evidence');
    expect($evidence->details['reason'])->toBe('unsupported_method_call_in_condition');
    expect($evidence->details['translatable'])->toBeFalse();
    expect($evidence->details['extraMethodCalls'])->toContain('$this->fee($a + 1)');
    expect($evidence->failureLocation?->file)->toBe(checkContractFixtureFile());
});

it('evaluates extra-call expressions in DeclaredSemantics only with a method evaluator hook', function (): void {
    $contract = (new MethodContractDiscovery())->discover(FeeMonotonic::class, 'fee');
    $expression = $contract->ensures[0]->expression;
    $semantics = new DeclaredSemantics();

    expect(fn() => $semantics->evaluate($expression, ['a' => 1, ResultExpression::ASSIGNMENT_KEY => 2]))
        ->toThrow(InvalidArgumentException::class, 'without a method-call evaluator');

    $evaluated = $semantics->evaluate(
        $expression,
        ['a' => 1, ResultExpression::ASSIGNMENT_KEY => 2],
        static function (MethodCallExpression $call, array $arguments): BigInteger {
            expect($call->formatDeclaration())->toBe('$this->fee($a + 1)');
            expect($arguments)->toHaveCount(1);

            return BigInteger::fromInt(4);
        },
    );

    expect($evaluated)->toBeTrue();
});

it('generates repeatable inputs for the same seed, varies them across seeds and shows the seed on failure', function (): void {
    $contract = (new MethodContractDiscovery())->discover(SafeIdentity::class, 'identity');
    $generator = new ContractInputGenerator();
    $first = $generator->generate($contract, seed: 42);
    $second = $generator->generate($contract, seed: 42);
    $different = $generator->generate($contract, seed: 43);

    expect($first)->toBe($second);
    expect($first)->not->toBe($different);

    $checker = new ContractChecker();
    $failureA = $checker->check(WrongAddition::class, 'add', seed: 123);
    $failureB = $checker->check(WrongAddition::class, 'add', seed: 123);

    expect($failureA->seed)->toBe(123);
    expect($failureA->evidence->details['seed'])->toBe(123);
    expect($failureA->evidence->summary)->toBe($failureB->evidence->summary);
    expect($failureA->evidence->details['failure'])->toBe($failureB->evidence->details['failure']);
    expect($failureA->describe())->toContain('seed=123')
        ->toContain('Seed: 123');
});

it('supports chainable seed and user-added inputs through ContractCheckDefinition', function (): void {
    $seen = [];
    $contract = (new MethodContractDiscovery())->discover(SafeIdentity::class, 'identity');
    $checker = new ContractChecker();
    $result = $checker->checkContract(
        $contract,
        function (int $x) use (&$seen): int {
            $seen[] = $x;

            return $x;
        },
        seed: 9,
        extraInputs: [['x' => 777]],
    );

    expect($result->isSuccessful())->toBeTrue($result->describe());
    expect($seen)->toContain(777);
    expect($result->inputCount)->toBe($result->generatedInputs + 1);
    expect($result->evidence->details['checkedSamples'])->toBe($result->inputCount);

    $definition = (new ContractCheckDefinition(SafeIdentity::class, 'identity'))
        ->seed(13)
        ->withInputs([['x' => 888], ['x' => 999]])
        ->addInput(['x' => 1234]);

    expect($definition->seedValue())->toBe(13);
    $definitionResult = $definition->check();
    expect($definitionResult->isSuccessful())->toBeTrue($definitionResult->describe());
    expect($definitionResult->seed)->toBe(13);
    expect($definitionResult->inputCount)->toBe($definitionResult->generatedInputs + 3);
    expect($definitionResult->evidence->details['seed'])->toBe(13);

    $single = (new ContractCheckDefinition(SafeIdentity::class, 'identity'))
        ->withSeed(21)
        ->inputs(['x' => 4321])
        ->input(['x' => 5678]);
    $singleResult = $single->check();
    expect($singleResult->isSuccessful())->toBeTrue();
    expect($singleResult->inputCount)->toBe($singleResult->generatedInputs + 2);
});

it('registers a Pest test with checkContract, prints seed/counts and fails clearly', function (): void {
    $root = Tools::root();
    $directory = Tools::buildDirectory('issue62-check-contract-pest');
    Tools::ensureDirectory($directory . '/tests');
    $bootstrap = $root . '/vendor/autoload.php';
    $fixture = checkContractFixtureFile();

    file_put_contents($directory . '/phpunit.xml', <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="{$bootstrap}" colors="true">
    <testsuites>
        <testsuite name="Issue 62 Check Contract">
            <directory>tests</directory>
        </testsuite>
    </testsuites>
</phpunit>
XML);

    file_put_contents($directory . '/tests/CheckContractApiTest.php', <<<PHP
<?php

declare(strict_types=1);

use PestFormalFixture\Contracts\BoundedAddition;
use PestFormalFixture\Contracts\BoundaryWrong;
use PestFormalFixture\Contracts\SafeIdentity;

use function Pest\Formal\checkContract;

require_once '{$fixture}';

it('exposes the chainable checkContract API', function (): void {
    expect(function_exists('Pest\\\\Formal\\\\checkContract'))->toBeTrue();
    expect(function_exists('Pest\\\\Formal\\\\checkContract'))->toBeTrue();
});

checkContract(SafeIdentity::class, 'identity')
    ->seed(77)
    ->withInputs([['x' => 4242]])
    ->addInput(['x' => 4343]);

checkContract(BoundedAddition::class, 'add', seed: 33, inputs: [['a' => 2, 'b' => 3]]);

checkContract(BoundaryWrong::class, 'bump')
    ->seed(55)
    ->withInputs([['x' => 10]]);
PHP);

    $expectedSafeInputs = count((new ContractInputGenerator())->generate(
        (new MethodContractDiscovery())->discover(SafeIdentity::class, 'identity'),
        seed: 77,
    )) + 2;

    $process = Tools::run([
        PHP_BINARY,
        $root . '/vendor/bin/pest',
        '--colors=never',
        '--configuration=phpunit.xml',
    ], $directory, 120);
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(1, $output);
    expect($output)->toContain('Contract check ' . SafeIdentity::class . '::identity')
        ->toContain('Contract check ' . BoundedAddition::class . '::add')
        ->toContain('Contract check ' . BoundaryWrong::class . '::bump')
        ->toContain('Seed: 77')
        ->toContain('Seed: 33')
        ->toContain('Seed: 55')
        ->toContain('this is a test, not a proof')
        ->toContain('Inputs: ' . $expectedSafeInputs)
        ->toContain('postcondition')
        ->toContain('$this->bump($x)')
        ->toContain('"x":10')
        ->toContain('result 10')
        ->toContain('CheckContractMethods.php:')
        ->toContain('sampled_php_check');
});
