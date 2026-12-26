<?php

declare(strict_types=1);

use Pest\Formal\Counterexample\CounterexampleReplay;
use Pest\Formal\Counterexample\CounterexampleReplayStatus;
use Pest\Formal\Counterexample\MinimizationBudget;
use Pest\Formal\Counterexample\WitnessMinimizer;
use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Source\PhpTargetPlatform;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Witness\InvalidWitnessException;
use Pest\Formal\Witness\ReproducibilityMetadata;
use Pest\Formal\Witness\Witness;
use Pest\Formal\Witness\WitnessSemantics;

require_once __DIR__ . '/../../fixtures/php-semantics/src/ArithmeticMethods.php';

function replayBoundaryProperty(): PropertySpecification
{
    return (new PropertyParser())->parse(
        'boundary x < 10',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => 0 <= $x,
        fn($x) => $x < 10,
    );
}

function replayWitness(PropertySpecification $property, array $assignments, ?WitnessSemantics $semantics = null): Witness
{
    return Witness::forProperty(
        $property,
        $assignments,
        new ReproducibilityMetadata('replay-test', PhpTargetPlatform::TARGET, null, 7, ['case' => 'api']),
        $semantics,
    );
}

function counterexampleFixtureDirectory(): string
{
    return Tools::root() . '/fixtures/counterexample';
}

function replayedCommand(string $output): string
{
    if (preg_match('/^Replay: (.+)$/m', $output, $matches) !== 1) {
        throw new RuntimeException('Replay command was not printed.');
    }

    return trim($matches[1]);
}

function runCounterexampleCli(array $arguments, ?string $cwd = null): Symfony\Component\Process\Process
{
    return Tools::run([
        PHP_BINARY,
        Tools::root() . '/bin/pest-formal',
        ...$arguments,
    ], $cwd ?? Tools::root(), 60);
}

it('independently rechecks before refuting and minimizes within a fixed budget', function (): void {
    $property = replayBoundaryProperty();
    $witness = replayWitness($property, ['x' => 15]);
    $replay = new CounterexampleReplay();

    $result = $replay->replay(
        $property,
        $witness,
        replayCommand: 'replay-test-command',
    );

    expect($result->status)->toBe(CounterexampleReplayStatus::Refuted);
    expect($result->isRefuted())->toBeTrue();
    expect($result->originalWitness->values())->toBe(['x' => 15]);
    expect($result->minimizedWitness->values())->toBe(['x' => 10]);
    expect($result->minimization?->improved)->toBeTrue();
    expect($result->minimization?->attempts)->toBeLessThanOrEqual(200);
    expect($result->minimization?->budgetExhausted)->toBeFalse();
    expect($result->minimization?->maxAttempts)->toBe(200);
    expect($result->replayReport?->modelReplay->isModelViolation())->toBeTrue();
    expect($result->minimizedWitness->isFreshFor($property))->toBeTrue();
    expect(Witness::fromJson($result->minimizedWitness->toJson(), $property)->values())->toBe(['x' => 10]);
    expect($result->replayCommand)->toBe('replay-test-command');
    expect($result->describe())->toContain('Status: refuted');
    expect($result->describe())->toContain('Witness: {"x":15}');
    expect($result->describe())->toContain('Minimized: {"x":10}');
    expect($result->describe())->toContain('Replay: replay-test-command');

    $tight = $replay->replay(
        $property,
        $witness,
        budget: new MinimizationBudget(2),
        replayCommand: 'replay-tight',
    );
    expect($tight->isRefuted())->toBeTrue();
    expect($tight->minimization?->attempts)->toBe(2);
    expect($tight->minimization?->maxAttempts)->toBe(2);
    expect($tight->minimization?->budgetExhausted)->toBeTrue();
    expect($tight->minimization?->improved)->toBeFalse();
    expect($tight->minimizedWitness->values())->toBe(['x' => 15]);
    expect($tight->minimizedWitness->isFreshFor($property))->toBeTrue();

    $noMinimize = $replay->replay($property, $witness, minimize: false);
    expect($noMinimize->minimization)->toBeNull();
    expect($noMinimize->minimizedWitness->values())->toBe(['x' => 15]);

    $minimizer = new WitnessMinimizer();
    $minimized = $minimizer->minimize($property, $witness, new MinimizationBudget(200));
    expect($minimized->minimizedValues)->toBe(['x' => 10]);
    expect($minimized->attempts)->toBeLessThanOrEqual(200);
    expect($minimized->budgetExhausted)->toBeFalse();

    $budgetLimited = $minimizer->minimize($property, $witness, new MinimizationBudget(1));
    expect($budgetLimited->attempts)->toBe(1);
    expect($budgetLimited->budgetExhausted)->toBeTrue();
    expect($budgetLimited->minimizedValues)->toBe(['x' => 15]);

    $partial = $minimizer->minimize($property, $witness, new MinimizationBudget(20));
    expect($partial->attempts)->toBeLessThanOrEqual(20);
    expect($partial->budgetExhausted)->toBeTrue();
    expect($partial->minimizedValues['x'])->toBeGreaterThan(10);
    expect($partial->minimizedValues['x'])->toBeLessThan(15);

    expect(fn() => $minimizer->minimize($property, replayWitness($property, ['x' => 5])))
        ->toThrow(InvalidWitnessException::class, 'does not satisfy the assumptions and violate');
});

it('rejects stale and non-refuting witnesses before reporting refutation or invoking PHP', function (): void {
    $property = replayBoundaryProperty();
    $changedBindings = [new VariableBinding('x', ExpressionType::Integer)];
    $changed = (new PropertyParser())->parse(
        'boundary x < 10',
        $changedBindings,
        fn($x) => 0 <= $x,
        fn($x) => $x < 11,
    );
    $stale = replayWitness($changed, ['x' => 15]);
    $called = false;
    $phpPredicate = function (int $x) use (&$called): bool {
        $called = true;

        return false;
    };
    $replay = new CounterexampleReplay();

    $staleResult = $replay->replay($property, $stale, $phpPredicate, replayCommand: 'replay-stale');
    expect($staleResult->status)->toBe(CounterexampleReplayStatus::StaleWitness);
    expect($staleResult->isStale())->toBeTrue();
    expect($staleResult->isRefuted())->toBeFalse();
    expect($staleResult->minimization)->toBeNull();
    expect($staleResult->message)->toContain('stale for property');
    expect($staleResult->replayCommand)->toBe('replay-stale');
    expect($called)->toBeFalse();
    expect($staleResult->describe())->toContain('Status: stale_witness')->toContain('Replay: replay-stale');

    $staleSemantics = replayWitness($property, ['x' => 15], new WitnessSemantics('pest-formal.unbounded-integers', 99));
    $staleSemanticsResult = $replay->replay($property, $staleSemantics);
    expect($staleSemanticsResult->status)->toBe(CounterexampleReplayStatus::StaleWitness);
    expect($staleSemanticsResult->message)->toContain('semantics');

    $modelFailure = $replay->replay($property, replayWitness($property, ['x' => 5]), $phpPredicate);
    expect($modelFailure->status)->toBe(CounterexampleReplayStatus::ModelFailure);
    expect($modelFailure->isRefuted())->toBeFalse();
    expect($modelFailure->minimization)->toBeNull();
    expect($called)->toBeFalse();
    expect($modelFailure->message)->toContain('does not satisfy the assumptions and violate');
});

it('distinguishes PHP divergence and PHP failure from model violations', function (): void {
    $property = replayBoundaryProperty();
    $witness = replayWitness($property, ['x' => 15]);
    $replay = new CounterexampleReplay();

    $divergence = $replay->replay($property, $witness, fn(int $x): bool => true, replayCommand: 'replay-divergence');
    expect($divergence->status)->toBe(CounterexampleReplayStatus::PhpDivergence);
    expect($divergence->isPhpDivergence())->toBeTrue();
    expect($divergence->isRefuted())->toBeFalse();
    expect($divergence->replayReport?->modelReplay->isModelViolation())->toBeTrue();
    expect($divergence->replayReport?->phpValue)->toBeTrue();
    expect($divergence->minimizedWitness->values())->toBe(['x' => 10]);
    expect($divergence->describe())->toContain('Status: php_divergence');
    expect($divergence->describe())->toContain('Model replay: assumption=true conclusion=false (model violation)');
    expect($divergence->describe())->toContain('PHP predicate: true');
    expect($divergence->describe())->toContain('Replay classification: php_divergence');

    $failure = $replay->replay(
        $property,
        $witness,
        function (int $x): bool {
            throw new TypeError('simulated PHP failure');
        },
        replayCommand: 'replay-failure',
    );
    expect($failure->status)->toBe(CounterexampleReplayStatus::PhpFailure);
    expect($failure->isPhpFailure())->toBeTrue();
    expect($failure->isRefuted())->toBeFalse();
    expect($failure->replayReport?->modelReplay->isModelViolation())->toBeTrue();
    expect($failure->replayReport?->phpError)->toContain('TypeError')->toContain('simulated PHP failure');
    expect($failure->describe())->toContain('Status: php_failure');
    expect($failure->describe())->toContain('PHP failure: TypeError: simulated PHP failure');

    $boundary = (new PropertyParser())->parse(
        'php subtraction overflow boundary',
        [new VariableBinding('a', ExpressionType::Integer), new VariableBinding('b', ExpressionType::Integer)],
        fn($a, $b) => $b === 1,
        fn($a, $b) => $a - $b < $a - 2,
    );
    $overflowWitness = replayWitness($boundary, ['a' => PHP_INT_MIN, 'b' => 1]);
    $method = new PestFormalFixture\PhpSemantics\SubtractionMethod();
    $overflow = $replay->replay(
        $boundary,
        $overflowWitness,
        fn(int $a, int $b): bool => $method->sub($a, $b) < $a - 2,
        new MinimizationBudget(5),
        'replay-overflow',
    );
    expect($overflow->status)->toBe(CounterexampleReplayStatus::PhpFailure);
    expect($overflow->replayReport?->modelReplay->isModelViolation())->toBeTrue();
    expect($overflow->replayReport?->phpError)->toContain('TypeError');
    expect($overflow->minimization?->attempts)->toBeLessThanOrEqual(5);
});

it('replays, minimizes and prints replay commands from the CLI', function (): void {
    $fixture = counterexampleFixtureDirectory();
    $spec = $fixture . '/property.php';
    $witnessPath = $fixture . '/witness.json';
    $php = $fixture . '/predicate.php';

    $process = runCounterexampleCli([
        'replay',
        '--spec=' . $spec,
        '--witness=' . $witnessPath,
        '--php=' . $php,
        '--budget=200',
    ]);
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('Status: refuted');
    expect($output)->toContain('Witness: {"captured":2,"refunded":0,"amount":3}');
    expect($output)->toContain('Minimized: {"captured":0,"refunded":0,"amount":1}');
    expect($output)->toContain('Minimization: attempts=4/200, improved=yes, budgetExhausted=no');
    expect($output)->toContain('Replay classification: model_violation');
    expect($output)->toContain('Replay: ');

    $command = replayedCommand($output);
    $replayAgain = Tools::run(['sh', '-c', $command], Tools::root(), 60);
    $replayOutput = $replayAgain->getOutput() . $replayAgain->getErrorOutput();
    expect($replayAgain->getExitCode())->toBe(0, $replayOutput);
    expect($replayOutput)->toContain('Status: refuted');
    expect($replayOutput)->toContain('Minimized: {"captured":0,"refunded":0,"amount":1}');

    $build = Tools::buildDirectory('counterexample-cli');
    $minimizedPath = $build . '/minimized.json';
    file_put_contents($minimizedPath, str_repeat('stale witness data ', 256));
    chmod($minimizedPath, 0o600);
    clearstatcache(true, $minimizedPath);
    $originalInode = fileinode($minimizedPath);
    $withOutput = runCounterexampleCli([
        'minimize',
        '--spec=' . $spec,
        '--witness=' . $witnessPath,
        '--php=' . $php,
        '--budget=200',
        '--output=' . $minimizedPath,
    ]);
    $outputWithOutput = $withOutput->getOutput() . $withOutput->getErrorOutput();
    expect($withOutput->getExitCode())->toBe(0, $outputWithOutput);
    expect(file_exists($minimizedPath))->toBeTrue();
    $minimizedJson = (string) file_get_contents($minimizedPath);
    $property = require $spec;
    $minimizedWitness = Witness::fromJson($minimizedJson, $property);
    expect($minimizedWitness->values())->toBe(['captured' => 0, 'refunded' => 0, 'amount' => 1]);
    clearstatcache(true, $minimizedPath);
    expect(fileinode($minimizedPath))->not->toBe($originalInode);
    expect(fileperms($minimizedPath) & 0o777)->toBe(0o600);
    expect(glob($build . '/.minimized.json.*.tmp'))->toBe([]);
    expect($outputWithOutput)->toContain('--witness=' . $minimizedPath);
    $minimizedReplay = Tools::run(['sh', '-c', replayedCommand($outputWithOutput)], Tools::root(), 60);
    expect($minimizedReplay->getExitCode())->toBe(0, $minimizedReplay->getOutput() . $minimizedReplay->getErrorOutput());

    $jsonProcess = runCounterexampleCli([
        'replay',
        '--spec=' . $spec,
        '--witness=' . $witnessPath,
        '--php=' . $php,
        '--budget=200',
        '--json',
    ]);
    expect($jsonProcess->getExitCode())->toBe(0, $jsonProcess->getOutput() . $jsonProcess->getErrorOutput());
    $decoded = json_decode($jsonProcess->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['status'])->toBe('refuted');
    expect($decoded['witness']['assignments'])->toBe([
        ['name' => 'captured', 'type' => 'integer', 'value' => '0'],
        ['name' => 'refunded', 'type' => 'integer', 'value' => '0'],
        ['name' => 'amount', 'type' => 'integer', 'value' => '1'],
    ]);
    expect($decoded['minimization']['attempts'])->toBe(4);
    expect($decoded['replayCommand'])->toContain('--spec=' . $spec);
});

it('rejects stale, incomplete and divergent witness input from the CLI', function (): void {
    $fixture = counterexampleFixtureDirectory();
    $spec = $fixture . '/property.php';
    $witnessPath = $fixture . '/witness.json';
    $build = Tools::buildDirectory('counterexample-cli-invalid');

    $valid = json_decode((string) file_get_contents($witnessPath), true, 512, JSON_THROW_ON_ERROR);

    $staleData = $valid;
    $staleData['property']['fingerprint'] = str_repeat('0', 64);
    $stalePath = $build . '/stale.json';
    file_put_contents($stalePath, json_encode($staleData, JSON_THROW_ON_ERROR) . "\n");

    $stale = runCounterexampleCli(['replay', '--spec=' . $spec, '--witness=' . $stalePath, '--php=' . $fixture . '/predicate.php']);
    $staleOutput = $stale->getOutput() . $stale->getErrorOutput();
    expect($stale->getExitCode())->toBe(1, $staleOutput);
    expect($staleOutput)->toContain('Status: stale_witness');
    expect($staleOutput)->not->toContain('Status: refuted');
    expect($staleOutput)->toContain('stale for property');
    expect($staleOutput)->toContain('Replay: ');

    $staleSemanticsData = $valid;
    $staleSemanticsData['semantics']['version'] = 99;
    $staleSemanticsPath = $build . '/stale-semantics.json';
    file_put_contents($staleSemanticsPath, json_encode($staleSemanticsData, JSON_THROW_ON_ERROR) . "\n");
    $staleSemantics = runCounterexampleCli(['replay', '--spec=' . $spec, '--witness=' . $staleSemanticsPath]);
    $staleSemanticsOutput = $staleSemantics->getOutput() . $staleSemantics->getErrorOutput();
    expect($staleSemantics->getExitCode())->toBe(1, $staleSemanticsOutput);
    expect($staleSemanticsOutput)->toContain('Status: stale_witness');
    expect($staleSemanticsOutput)->toContain('semantics');

    $incompleteData = $valid;
    unset($incompleteData['reproducibility']);
    $incompletePath = $build . '/incomplete.json';
    file_put_contents($incompletePath, json_encode($incompleteData, JSON_THROW_ON_ERROR) . "\n");
    $incomplete = runCounterexampleCli(['replay', '--spec=' . $spec, '--witness=' . $incompletePath]);
    $incompleteOutput = $incomplete->getOutput() . $incomplete->getErrorOutput();
    expect($incomplete->getExitCode())->toBe(1, $incompleteOutput);
    expect($incompleteOutput)->toContain('Status: invalid_witness');
    expect($incompleteOutput)->toContain('Missing witness field: reproducibility');
    expect($incompleteOutput)->toContain('Replay: ');

    $divergent = runCounterexampleCli([
        'replay',
        '--spec=' . $spec,
        '--witness=' . $witnessPath,
        '--php=' . $fixture . '/predicate-diverges.php',
    ]);
    $divergentOutput = $divergent->getOutput() . $divergent->getErrorOutput();
    expect($divergent->getExitCode())->toBe(1, $divergentOutput);
    expect($divergentOutput)->toContain('Status: php_divergence');
    expect($divergentOutput)->not->toContain('Status: refuted');
    expect($divergentOutput)->toContain('Model replay: assumption=true conclusion=false (model violation)');
    expect($divergentOutput)->toContain('PHP predicate: true');
    expect($divergentOutput)->toContain('Replay classification: php_divergence');

    $failure = runCounterexampleCli([
        'replay',
        '--spec=' . $spec,
        '--witness=' . $witnessPath,
        '--php=' . $fixture . '/predicate-failure.php',
    ]);
    $failureOutput = $failure->getOutput() . $failure->getErrorOutput();
    expect($failure->getExitCode())->toBe(1, $failureOutput);
    expect($failureOutput)->toContain('Status: php_failure');
    expect($failureOutput)->toContain('PHP failure: TypeError: simulated PHP arithmetic failure');
    expect($failureOutput)->toContain('Model replay: assumption=true conclusion=false (model violation)');

    $nonRefutingData = $valid;
    $nonRefutingData['assignments'][0]['value'] = '0';
    $nonRefutingData['assignments'][1]['value'] = '0';
    $nonRefutingData['assignments'][2]['value'] = '0';
    $nonRefutingPath = $build . '/non-refuting.json';
    file_put_contents($nonRefutingPath, json_encode($nonRefutingData, JSON_THROW_ON_ERROR) . "\n");
    $badFingerprintData = $valid;
    $badFingerprintData['property']['fingerprint'] = 'not-a-fingerprint';
    $badFingerprintPath = $build . '/bad-fingerprint.json';
    file_put_contents($badFingerprintPath, json_encode($badFingerprintData, JSON_THROW_ON_ERROR) . "\n");
    $badFingerprint = runCounterexampleCli([
        'replay',
        '--spec=' . $spec,
        '--witness=' . $badFingerprintPath,
        '--json',
    ]);
    $badFingerprintOutput = $badFingerprint->getOutput() . $badFingerprint->getErrorOutput();
    expect($badFingerprint->getExitCode())->toBe(1, $badFingerprintOutput);
    expect($badFingerprintOutput)->not->toContain('Stack trace')->not->toContain('Uncaught');
    $badFingerprintJson = json_decode($badFingerprint->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($badFingerprintJson['status'])->toBe('invalid_witness');
    expect($badFingerprintJson['message'])->toContain('fingerprint');

    $badSemanticsData = $valid;
    $badSemanticsData['semantics']['version'] = 0;
    $badSemanticsPath = $build . '/bad-semantics.json';
    file_put_contents($badSemanticsPath, json_encode($badSemanticsData, JSON_THROW_ON_ERROR) . "\n");
    $badSemantics = runCounterexampleCli([
        'replay',
        '--spec=' . $spec,
        '--witness=' . $badSemanticsPath,
        '--json',
    ]);
    $badSemanticsOutput = $badSemantics->getOutput() . $badSemantics->getErrorOutput();
    expect($badSemantics->getExitCode())->toBe(1, $badSemanticsOutput);
    expect($badSemanticsOutput)->not->toContain('Stack trace')->not->toContain('Uncaught');
    $badSemanticsJson = json_decode($badSemantics->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($badSemanticsJson['status'])->toBe('invalid_witness');
    expect($badSemanticsJson['message'])->toContain('semantics version');

    $nonRefuting = runCounterexampleCli(['replay', '--spec=' . $spec, '--witness=' . $nonRefutingPath]);
    $nonRefutingOutput = $nonRefuting->getOutput() . $nonRefuting->getErrorOutput();
    expect($nonRefuting->getExitCode())->toBe(1, $nonRefutingOutput);
    expect($nonRefutingOutput)->toContain('Status: model_failure');
    expect($nonRefutingOutput)->toContain('does not satisfy the assumptions and violate');
});

it('runs the counterexample fixture through Pest CLI and replays its minimized witness', function (): void {
    $fixture = counterexampleFixtureDirectory();

    if (! is_file($fixture . '/vendor/bin/pest') || ! is_file($fixture . '/vendor/bin/pest-formal')) {
        Tools::removeDirectory($fixture . '/vendor');
        @unlink($fixture . '/composer.lock');

        $install = Tools::run([
            ...Tools::composerCommand(),
            'install',
            '--no-interaction',
            '--no-progress',
            '--prefer-dist',
        ], $fixture, 300);

        expect($install->getExitCode())->toBe(0, $install->getOutput() . $install->getErrorOutput());
    }

    expect(is_file($fixture . '/vendor/bin/pest-formal'))->toBeTrue();

    $process = Tools::run([PHP_BINARY, $fixture . '/vendor/bin/pest', '--colors=never'], $fixture, 180);
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('Counterexample refund off-by-one witness');
    expect($output)->toContain('Status: refuted');
    expect($output)->toContain('Minimized: {"captured":0,"refunded":0,"amount":1}');
    expect($output)->toContain('Replay: ');

    $replay = Tools::run(['sh', '-c', replayedCommand($output)], $fixture, 60);
    $replayOutput = $replay->getOutput() . $replay->getErrorOutput();
    expect($replay->getExitCode())->toBe(0, $replayOutput);
    expect($replayOutput)->toContain('Status: refuted');
    expect($replayOutput)->toContain('Minimized: {"captured":0,"refunded":0,"amount":1}');

    $installedCli = Tools::run([
        PHP_BINARY,
        $fixture . '/vendor/bin/pest-formal',
        'replay',
        '--spec=' . $fixture . '/property.php',
        '--witness=' . $fixture . '/witness.json',
        '--php=' . $fixture . '/predicate.php',
        '--budget=200',
    ], $fixture, 60);
    expect($installedCli->getExitCode())->toBe(0, $installedCli->getOutput() . $installedCli->getErrorOutput());
    expect($installedCli->getOutput())->toContain('Status: refuted');
});


it('formats and serializes unbacked enum witnesses in replay reports and CLI JSON', function (): void {
    require_once __DIR__ . '/../../fixtures/domain/UnbackedPaymentMode.php';
    $mode = \PestFormalFixture\Domain\UnbackedPaymentMode::class;

    $property = (new PropertyParser())->parse(
        'live mode requires positive value',
        [
            new VariableBinding('mode', ExpressionType::Enum, enumClass: $mode),
            new VariableBinding('value', ExpressionType::Integer),
        ],
        fn($mode, $value) => match ($mode) {
            \PestFormalFixture\Domain\UnbackedPaymentMode::Sandbox => $value === 0,
            \PestFormalFixture\Domain\UnbackedPaymentMode::Live => 0 <= $value,
        },
        fn($mode, $value) => match ($mode) {
            \PestFormalFixture\Domain\UnbackedPaymentMode::Sandbox => true,
            \PestFormalFixture\Domain\UnbackedPaymentMode::Live => 0 < $value,
        },
    );
    $witness = replayWitness($property, [
        'mode' => \PestFormalFixture\Domain\UnbackedPaymentMode::Live,
        'value' => 0,
    ]);
    $result = (new CounterexampleReplay())->replay($property, $witness, budget: new MinimizationBudget(10), replayCommand: 'replay-enum');
    $enumLabel = $mode . '::Live';

    expect($result->status)->toBe(CounterexampleReplayStatus::Refuted);
    expect($result->describe())->toContain('Witness: {"mode":"' . str_replace('\\', '\\\\', $enumLabel) . '","value":0}')
        ->toContain('Minimization: attempts=0/10');
    expect($result->minimization?->describe())->toContain(str_replace('\\', '\\\\', $enumLabel));
    $encoded = json_encode($result->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['minimization']['original']['mode'])->toBe($enumLabel);
    expect($decoded['minimization']['minimized']['mode'])->toBe($enumLabel);

    $build = Tools::buildDirectory('counterexample-enum-cli');
    $specPath = $build . '/property.php';
    $fixture = var_export(__DIR__ . '/../../fixtures/domain/UnbackedPaymentMode.php', true);
    file_put_contents($specPath, <<<PHP
<?php

declare(strict_types=1);

require_once {$fixture};

use Pest\\Formal\\Dsl\\PropertyParser;
use Pest\\Formal\\Expression\\ExpressionType;
use Pest\\Formal\\Expression\\VariableBinding;

return (new PropertyParser)->parse(
    'live mode requires positive value',
    [
        new VariableBinding('mode', ExpressionType::Enum, enumClass: \\PestFormalFixture\\Domain\\UnbackedPaymentMode::class),
        new VariableBinding('value', ExpressionType::Integer),
    ],
    fn (\$mode, \$value) => match (\$mode) {
        \\PestFormalFixture\\Domain\\UnbackedPaymentMode::Sandbox => \$value === 0,
        \\PestFormalFixture\\Domain\\UnbackedPaymentMode::Live => 0 <= \$value,
    },
    fn (\$mode, \$value) => match (\$mode) {
        \\PestFormalFixture\\Domain\\UnbackedPaymentMode::Sandbox => true,
        \\PestFormalFixture\\Domain\\UnbackedPaymentMode::Live => 0 < \$value,
    },
);
PHP);
    $witnessPath = $build . '/witness.json';
    file_put_contents($witnessPath, $witness->toJson());

    $text = runCounterexampleCli(['replay', '--spec=' . $specPath, '--witness=' . $witnessPath, '--budget=10']);
    $textOutput = $text->getOutput() . $text->getErrorOutput();
    expect($text->getExitCode())->toBe(0, $textOutput);
    expect($textOutput)->toContain('Status: refuted')
        ->toContain('Witness: {"mode":"' . str_replace('\\', '\\\\', $enumLabel) . '","value":0}')
        ->toContain('Replay: ');

    $json = runCounterexampleCli(['replay', '--spec=' . $specPath, '--witness=' . $witnessPath, '--budget=10', '--json']);
    $jsonOutput = $json->getOutput() . $json->getErrorOutput();
    expect($json->getExitCode())->toBe(0, $jsonOutput);
    $decodedJson = json_decode($jsonOutput, true, 512, JSON_THROW_ON_ERROR);
    expect($decodedJson['status'])->toBe('refuted');
    expect($decodedJson['minimization']['minimized']['mode'])->toBe($enumLabel);
    expect($decodedJson['witness']['assignments'][0]['value']['case'])->toBe('Live');
});
