<?php

declare(strict_types=1);

use Pest\Formal\Arithmetic\ArithmeticBoundaryCase;
use Pest\Formal\Arithmetic\ArithmeticDifferentialReport;
use Pest\Formal\Arithmetic\ArithmeticDifferentialSuite;
use Pest\Formal\Arithmetic\ArithmeticEdgeCases;
use Pest\Formal\Arithmetic\ArithmeticOperation;
use Pest\Formal\Arithmetic\ArithmeticDiscrepancy;
use Pest\Formal\Arithmetic\PhpArithmeticModel;
use Pest\Formal\Arithmetic\PhpArithmeticObservation;
use Pest\Formal\Arithmetic\PhpArithmeticOutcome;
use Pest\Formal\Arithmetic\PhpArithmeticProbe;
use Pest\Formal\Source\PhpTargetPlatform;
use Pest\Formal\Tests\Support\Tools;
use PestFormalFixture\PhpSemantics\Mutants\BoundMutationModel;
use PestFormalFixture\PhpSemantics\Mutants\RoundingDivisionModel;

require_once __DIR__ . '/../../fixtures/php-semantics/src/ArithmeticModels.php';

it('generates deterministic edge pairs including zero, negative operands and both extrema', function (): void {
    $values = ArithmeticEdgeCases::boundaryValues();

    expect($values)->toContain(PHP_INT_MIN, PHP_INT_MIN + 1, -2, -1, 0, 1, 2, PHP_INT_MAX - 1, PHP_INT_MAX);
    expect($values)->toBe([
        PHP_INT_MIN,
        PHP_INT_MIN + 1,
        -2,
        -1,
        0,
        1,
        2,
        PHP_INT_MAX - 1,
        PHP_INT_MAX,
    ]);

    $first = ArithmeticEdgeCases::generate();
    $second = ArithmeticEdgeCases::generate();

    expect($first)->toHaveCount(324);
    expect(array_map(static fn(ArithmeticBoundaryCase $case): string => $case->id(), $first))
        ->toBe(array_map(static fn(ArithmeticBoundaryCase $case): string => $case->id(), $second));
    expect(count(array_unique(array_map(static fn(ArithmeticBoundaryCase $case): string => $case->id(), $first))))->toBe(324);
    expect(array_values(array_unique(array_map(static fn(ArithmeticBoundaryCase $case): string => $case->operation->value, $first))))
        ->toBe(['add', 'subtract', 'multiply', 'intdiv']);
    expect($first[0]->operation)->toBe(ArithmeticOperation::Add);
    expect($first[0]->left)->toBe(PHP_INT_MIN);
    expect($first[0]->right)->toBe(PHP_INT_MIN);
    expect($first[count($first) - 1]->operation)->toBe(ArithmeticOperation::IntDiv);
    expect($first[count($first) - 1]->left)->toBe(PHP_INT_MAX);
    expect($first[count($first) - 1]->right)->toBe(PHP_INT_MAX);
});

it('runs the differential suite against a real PHP process with no discrepancies', function (): void {
    $report = (new ArithmeticDifferentialSuite())->run();

    expect($report->isClean())->toBeTrue($report->describe());
    expect($report->totalCases)->toBe(324);
    expect($report->matchedCases)->toBe(324);
    expect($report->discrepancyCount())->toBe(0);
    expect($report->discrepancies)->toBe([]);
    expect($report->platform->describe())->toContain('PHP 8.4')->toContain('64-bit');
    expect($report->describe())->toContain('324 cases, 324 matched, 0 discrepancies');
    expect($report->toArray()['format'])->toBe(ArithmeticDifferentialReport::FORMAT);
    expect($report->toArray()['version'])->toBe(1);
    expect($report->toArray()['excludedArithmetic'])->toContain(
        'floating-point operators and `/` (PHP float results, rounding and NaN/INF)',
    );
});

it('distinguishes value, runtime type, exception class and target mismatches', function (): void {
    $probe = new PhpArithmeticProbe();

    $valueObservation = $probe->observe(new ArithmeticBoundaryCase(ArithmeticOperation::IntDiv, -7, 2));
    expect($valueObservation->mismatch(PhpArithmeticOutcome::value(-3)))->toBeNull();
    expect($valueObservation->mismatch(PhpArithmeticOutcome::value(-4)))->toContain('expected value -4, observed -3');
    expect($valueObservation->mismatch(PhpArithmeticOutcome::overflow()))->toContain('expected overflow runtime type float, observed int');

    $overflowObservation = $probe->observe(new ArithmeticBoundaryCase(ArithmeticOperation::Add, PHP_INT_MAX, 1));
    expect($overflowObservation->mismatch(PhpArithmeticOutcome::overflow()))->toBeNull();
    expect($overflowObservation->mismatch(PhpArithmeticOutcome::value(PHP_INT_MIN)))->toContain('expected runtime type int, observed float');

    $zeroDivision = $probe->observe(new ArithmeticBoundaryCase(ArithmeticOperation::IntDiv, 1, 0));
    expect($zeroDivision->mismatch(PhpArithmeticOutcome::divisionByZero()))->toBeNull();
    expect($zeroDivision->mismatch(PhpArithmeticOutcome::arithmeticError()))->toContain('expected exception ArithmeticError, observed DivisionByZeroError');

    $minDivision = $probe->observe(new ArithmeticBoundaryCase(ArithmeticOperation::IntDiv, PHP_INT_MIN, -1));
    expect($minDivision->mismatch(PhpArithmeticOutcome::arithmeticError()))->toBeNull();
    expect($minDivision->mismatch(PhpArithmeticOutcome::divisionByZero()))->toContain('expected exception DivisionByZeroError, observed ArithmeticError');

    $wrongTarget = PhpArithmeticObservation::fromArray([
        ...$valueObservation->toArray(),
        'phpVersion' => '8.3.0',
    ]);
    expect($wrongTarget->mismatch(PhpArithmeticOutcome::value(-3), PhpTargetPlatform::declared()))
        ->toContain('observer target mismatch')
        ->toContain('PHP 8.3.0');
});

it('retains replayable discrepancies and catches intentional rounding and bound mutations', function (): void {
    $roundingSuite = new ArithmeticDifferentialSuite(new RoundingDivisionModel());
    $roundingReport = $roundingSuite->run();
    $roundingReport->describe();

    expect($roundingReport->isClean())->toBeFalse();
    expect($roundingReport->discrepancyCount())->toBe(18);
    expect($roundingReport->matchedCases)->toBe(324 - 18);
    expect($roundingReport->discrepancies[0]->case->operation)->toBe(ArithmeticOperation::IntDiv);
    expect($roundingReport->discrepancies[0]->reason)->toContain('expected value');
    expect($roundingReport->describe())->toContain('operation=intdiv')->toContain('mismatch=expected value');

    $directory = Tools::buildDirectory('arithmetic-differential');
    $saved = $directory . '/rounding-discrepancies.json';
    $roundingReport->saveDiscrepancies($saved);
    expect(is_file($saved))->toBeTrue();
    $decoded = json_decode((string) file_get_contents($saved), true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['format'])->toBe(ArithmeticDifferentialReport::FORMAT);
    expect($decoded['version'])->toBe(1);
    expect($decoded['discrepancyCount'])->toBe(18);
    expect($decoded['discrepancies'])->toHaveCount(18);
    expect($decoded['discrepancies'][0]['case'])->toHaveKeys(['operation', 'left', 'right']);
    expect($decoded['discrepancies'][0]['expected'])->toHaveKeys(['kind', 'value']);
    expect($decoded['discrepancies'][0]['observed'])->toHaveKeys(['status', 'type', 'value', 'phpVersion']);
    expect($decoded['replayCases'])->toHaveCount(18);
    expect($decoded['excludedArithmetic'])->not->toBeEmpty();
    expect($decoded['excludedArithmetic'][1])->toContain('modulo');

    $replayed = Tools::run([
        PHP_BINARY,
        Tools::root() . '/fixtures/php-semantics/arithmetic-probe.php',
        $saved,
    ], Tools::root(), 60);
    expect($replayed->getExitCode())->toBe(0, $replayed->getErrorOutput());
    $replayedObservations = json_decode($replayed->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($replayedObservations)->toHaveCount(18);
    expect($replayedObservations[0]['operation'])->toBe('intdiv');
    expect($replayedObservations[0]['status'])->toBe('value');
    expect($replayedObservations[0]['type'])->toBe('int');
    expect($replayedObservations[0]['value'])->toBe($decoded['discrepancies'][0]['observed']['value']);
    expect($roundingReport->replayCommand($saved))->toContain('arithmetic-probe.php')->toContain($saved);

    $firstDiscrepancy = $roundingReport->discrepancies[0];
    expect($firstDiscrepancy)->toBeInstanceOf(ArithmeticDiscrepancy::class);
    $fresh = $roundingSuite->replay($firstDiscrepancy);
    expect($fresh->toArray()['value'])->toBe($firstDiscrepancy->observed->value);
    expect($firstDiscrepancy->toArray()['reason'])->toContain('expected value');

    $boundSuite = new ArithmeticDifferentialSuite(new BoundMutationModel());
    $boundReport = $boundSuite->run();
    expect($boundReport->isClean())->toBeFalse();
    expect($boundReport->discrepancyCount())->toBe(4);
    expect($boundReport->discrepancies[0]->case->operation)->toBe(ArithmeticOperation::Add);
    expect($boundReport->discrepancies[0]->expected->isOverflow())->toBeTrue();
    expect($boundReport->discrepancies[0]->observed->type)->toBe('int');
    expect($boundReport->discrepancies[0]->reason)->toContain('expected overflow runtime type float, observed int');
    expect($boundReport->describe())->toContain('operation=add')->toContain('mismatch=expected overflow runtime type float, observed int');
});

it('runs the CI differential entry point and catches mutants through environment selection', function (): void {
    $script = Tools::root() . '/fixtures/php-semantics/differential.php';
    $correct = Tools::run([PHP_BINARY, $script], Tools::root(), 60);
    expect($correct->getExitCode())->toBe(0, $correct->getOutput() . $correct->getErrorOutput());
    expect($correct->getOutput())->toContain('324 cases, 324 matched, 0 discrepancies');

    $rounding = Tools::run([PHP_BINARY, $script], Tools::root(), 60, ['ARITHMETIC_MUTANT' => 'rounding']);
    expect($rounding->getExitCode())->toBe(1);
    expect($rounding->getOutput())->toContain('18 discrepancies')
        ->toContain('operation=intdiv')
        ->toContain('mismatch=expected value');

    $directory = Tools::buildDirectory('arithmetic-differential-ci');
    $saved = $directory . '/bound.json';
    $bound = Tools::run([PHP_BINARY, $script], Tools::root(), 60, [
        'ARITHMETIC_MUTANT' => 'bound',
        'ARITHMETIC_DISCREPANCY_FILE' => $saved,
    ]);
    expect($bound->getExitCode())->toBe(1);
    expect($bound->getOutput())->toContain('4 discrepancies')
        ->toContain('operation=add')
        ->toContain('Discrepancies saved: ' . $saved)
        ->toContain('Replay: ');
    expect(is_file($saved))->toBeTrue();
});

it('documents excluded arithmetic and the differential boundary', function (): void {
    $documentation = (string) file_get_contents(Tools::root() . '/docs/php-semantics.md');

    expect($documentation)->toContain('Differential suite (#21)')
        ->toContain('excluded arithmetic')
        ->toContain('modulo')
        ->toContain('floating-point')
        ->toContain('replay')
        ->toContain('RoundingDivisionModel')
        ->toContain('BoundMutationModel');
    expect(ArithmeticDifferentialSuite::EXCLUDED_ARITHMETIC)->toContain(
        'modulo `%` including its PHP_INT_MIN % -1 special case',
    );
    expect(ArithmeticDifferentialSuite::EXCLUDED_ARITHMETIC)->toContain(
        'casts, numeric-string coercion and non-strict typing',
    );
});

it('rejects probe observations whose operation, left or right metadata does not match the requested case', function (): void {
    $directory = Tools::buildDirectory('arithmetic-integrity-probe');
    $probeScript = $directory . '/misordered-probe.php';
    $observationBody = <<<'PHP_BODY'
$cases = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$observations = [];

foreach ($cases as $case) {
    $observations[] = [
        'operation' => $case['operation'],
        'left' => $case['left'],
        'right' => $case['right'],
        'phpVersion' => PHP_VERSION,
        'phpIntSize' => PHP_INT_SIZE,
        'phpIntMin' => (string) PHP_INT_MIN,
        'phpIntMax' => (string) PHP_INT_MAX,
        'status' => 'value',
        'type' => 'int',
        'value' => '0',
    ];
}
PHP_BODY;
    $prefix = "<?php\ndeclare(strict_types=1);\n";
    $suffix = "\necho json_encode(\$observations, JSON_THROW_ON_ERROR), \"\\n\";\n";
    file_put_contents($probeScript, $prefix . $observationBody . "\n\$observations = array_reverse(\$observations);" . $suffix);

    $suite = new ArithmeticDifferentialSuite(new PhpArithmeticModel(), new PhpArithmeticProbe($probeScript));
    expect(fn() => $suite->run())
        ->toThrow(RuntimeException::class, 'does not match requested case');

    file_put_contents($probeScript, $prefix . $observationBody . "\n\$observations[0]['operation'] = 'subtract';" . $suffix);
    $wrongSuite = new ArithmeticDifferentialSuite(new PhpArithmeticModel(), new PhpArithmeticProbe($probeScript));
    expect(fn() => $wrongSuite->run())
        ->toThrow(RuntimeException::class, 'got subtract(');
});
