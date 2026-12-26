<?php

declare(strict_types=1);

use Pest\Formal\Conformance\ScenarioConformanceRunner;
use Pest\Formal\Refund\RefundState;
use Pest\Formal\Refund\ScenarioExporter;
use Pest\Formal\Refund\ScenarioFixture;
use Pest\Formal\Refund\StepKind;
use Pest\Formal\Tests\Support\Tools;
use PestFormalFixture\Refund\DeclinedAccountingRefundService;
use PestFormalFixture\Refund\FixtureRefundImplementation;
use PestFormalFixture\Refund\OffByOneRefundService;
use PestFormalFixture\Refund\RefundService;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/../../fixtures/refund/src/RefundService.php';
require_once __DIR__ . '/../../fixtures/refund/src/OffByOneRefundService.php';
require_once __DIR__ . '/../../fixtures/refund/src/DeclinedAccountingRefundService.php';
require_once __DIR__ . '/../../fixtures/refund/src/FixtureRefundImplementation.php';

function refundFixtureDirectory(): string
{
    return Tools::root() . '/fixtures/refund';
}

function refundFixtureScenarioPath(int $seed = 42): string
{
    return refundFixtureDirectory() . "/scenarios/seed-{$seed}.json";
}

function ensureRefundFixtureInstalled(): void
{
    $fixture = refundFixtureDirectory();

    if (is_file($fixture . '/vendor/bin/pest')) {
        return;
    }

    $install = Tools::run([
        ...Tools::composerCommand(),
        'install',
        '--no-interaction',
        '--no-progress',
        '--prefer-dist',
    ], $fixture, 300);

    expect($install->getExitCode())->toBe(0, $install->getOutput() . $install->getErrorOutput());
}

function runRefundFixturePest(string $variant, array $arguments = []): Process
{
    ensureRefundFixtureInstalled();

    return Tools::run([
        PHP_BINARY,
        refundFixtureDirectory() . '/vendor/bin/pest',
        '--colors=never',
        ...$arguments,
    ], refundFixtureDirectory(), 180, ['REFUND_VARIANT' => $variant]);
}

/**
 * @return string
 */
function extractReplayCommand(string $output): string
{
    if (preg_match('/^Replay: (.+)$/m', $output, $matches) !== 1) {
        throw new RuntimeException('Replay command was not printed.');
    }

    return trim($matches[1]);
}

it('passes the correct PHP fixture and reports conformance counts separately from proven theorems', function (): void {
    $process = runRefundFixturePest('correct');
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    expect($output)->toContain('Lean proof Formal.Refund.reachable_cap');
    expect($output)->toContain('Conformance: 8/8 scenarios, 23/23 steps passed, 0 failures');
    expect($output)->toContain('separate from Lean theorem proofs');
    expect($output)->toContain('Conformance refund scenarios');
})->group('lean');

it('detects an injected off-by-one defect and prints seed, step, expected, observed and replay command', function (): void {
    $process = runRefundFixturePest('off-by-one');
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(1, $output);
    expect($output)->toContain('Seed: 42');
    expect($output)->toContain('Scenario: one-over');
    expect($output)->toContain('Step: 1');
    expect($output)->toContain('Expected: kind=declinedExceedsCap, state={"captured":"1000","refunded":"600"');
    expect($output)->toContain('Observed: kind=processed, state={"captured":"1000","refunded":"1001"');
    expect($output)->toContain('Replay: ');

    $replay = Tools::run(['sh', '-c', extractReplayCommand($output)], refundFixtureDirectory(), 60);
    $replayOutput = $replay->getOutput() . $replay->getErrorOutput();
    expect($replay->getExitCode())->toBe(1, $replayOutput);
    expect($replayOutput)->toContain('Replay seed=42 variant=off-by-one scenario=one-over step=1');
    expect($replayOutput)->toContain('Divergence reproduced');
})->group('lean');

it('detects an injected declined-refund accounting defect and replays it', function (): void {
    $process = runRefundFixturePest('declined-accounting');
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(1, $output);
    expect($output)->toContain('Seed: 42');
    expect($output)->toContain('Scenario: decline');
    expect($output)->toContain('Step: 0');
    expect($output)->toContain('Expected: kind=declinedByGateway, state={"captured":"1000","refunded":"0"');
    expect($output)->toContain('Observed: kind=declinedByGateway, state={"captured":"1000","refunded":"300"');
    expect($output)->toContain('Replay: ');

    $replay = Tools::run(['sh', '-c', extractReplayCommand($output)], refundFixtureDirectory(), 60);
    $replayOutput = $replay->getOutput() . $replay->getErrorOutput();
    expect($replay->getExitCode())->toBe(1, $replayOutput);
    expect($replayOutput)->toContain('Replay seed=42 variant=declined-accounting scenario=decline step=0');
    expect($replayOutput)->toContain('Divergence reproduced');
})->group('lean');

it('runs scenarios through the Pest-independent conformance runner and reports counts', function (): void {
    $fixture = ScenarioFixture::fromJson((string) file_get_contents(refundFixtureScenarioPath()));
    $runner = new ScenarioConformanceRunner(
        fn(int $seed, $scenario, $step, ?string $path): string => "replay {$seed} {$scenario->name} {$step->index}",
    );

    $passed = $runner->run($fixture, new FixtureRefundImplementation(new RefundService()));
    expect($passed->isSuccessful())->toBeTrue();
    expect($passed->seed)->toBe(42);
    expect($passed->scenarioCount)->toBe(8);
    expect($passed->completedScenarios)->toBe(8);
    expect($passed->stepCount)->toBe(23);
    expect($passed->passedSteps)->toBe(23);
    expect($passed->failedSteps)->toBe(0);
    expect($passed->failures)->toBe([]);
    expect($passed->summary())->toContain('Conformance: 8/8 scenarios, 23/23 steps passed, 0 failures');
    expect($passed->summary())->toContain('separate from Lean theorem proofs');
    $passed->assertPassed();

    $offByOne = $runner->run($fixture, new FixtureRefundImplementation(new OffByOneRefundService()));
    expect($offByOne->isSuccessful())->toBeFalse();
    expect($offByOne->firstFailure())->not->toBeNull();
    expect($offByOne->firstFailure()?->seed)->toBe(42);
    expect($offByOne->firstFailure()?->scenario)->toBe('one-over');
    expect($offByOne->firstFailure()?->step)->toBe(1);
    expect($offByOne->firstFailure()?->expectedKind)->toBe(StepKind::DeclinedExceedsCap);
    expect($offByOne->firstFailure()?->observedKind)->toBe(StepKind::Processed);
    expect($offByOne->firstFailure()?->expectedState->refunded)->toBe(600);
    expect($offByOne->firstFailure()?->observedState->refunded)->toBe(1001);
    expect($offByOne->firstFailure()?->replayCommand)->toBe('replay 42 one-over 1');
    expect($offByOne->describe())->toContain('Expected: kind=declinedExceedsCap');
    expect($offByOne->describe())->toContain('Observed: kind=processed');
    expect($offByOne->describe())->toContain('Replay: replay 42 one-over 1');

    $declined = $runner->run($fixture, new FixtureRefundImplementation(new DeclinedAccountingRefundService()));
    expect($declined->isSuccessful())->toBeFalse();
    expect($declined->firstFailure()?->scenario)->toBe('decline');
    expect($declined->firstFailure()?->step)->toBe(0);
    expect($declined->firstFailure()?->expectedState->refunded)->toBe(0);
    expect($declined->firstFailure()?->observedState->refunded)->toBe(300);
    expect($declined->firstFailure()?->observedState)->toBeInstanceOf(RefundState::class);
    expect(fn() => $declined->assertPassed())->toThrow(\Pest\Formal\Conformance\ConformanceFailed::class);
});

it('keeps generated scenario fixtures valid when exported with the Pest adapter', function (): void {
    $exported = (new ScenarioExporter())->export(42, 8);
    $fixture = ScenarioFixture::fromJson((string) file_get_contents(refundFixtureScenarioPath()));
    expect($exported->toArray())->toBe($fixture->toArray());

    $report = (new ScenarioConformanceRunner())->run($exported, new FixtureRefundImplementation(new RefundService()), refundFixtureScenarioPath());
    expect($report->isSuccessful())->toBeTrue();
    expect($report->summary())->toContain('Conformance: 8/8 scenarios, 23/23 steps passed, 0 failures');
})->group('lean');

it('reports implementation exceptions as structured conformance failures with seed, step, expected and replay', function (): void {
    $fixture = ScenarioFixture::fromJson((string) file_get_contents(refundFixtureScenarioPath()));
    $runner = new ScenarioConformanceRunner(
        fn(int $seed, $scenario, $step, ?string $path): string => "replay {$seed} {$scenario->name} {$step->index}",
    );
    $throwing = new class implements \Pest\Formal\Conformance\RefundImplementation {
        public function submit(
            \Pest\Formal\Refund\RefundState $state,
            \Pest\Formal\Refund\RefundRequest $request,
            \Pest\Formal\Refund\Outcome $outcome,
        ): \Pest\Formal\Conformance\RefundExecution {
            throw new RuntimeException('simulated implementation crash');
        }
    };

    $report = $runner->run($fixture, $throwing);
    expect($report->isSuccessful())->toBeFalse();
    expect($report->checkedSteps)->toBe(1);
    expect($report->passedSteps)->toBe(0);
    expect($report->failedSteps)->toBe(1);

    $failure = $report->firstFailure();
    expect($failure)->not->toBeNull();
    expect($failure->seed)->toBe(42);
    expect($failure->scenario)->toBe($fixture->scenarios[0]->name);
    expect($failure->step)->toBe(0);
    expect($failure->expectedKind)->toBe($fixture->scenarios[0]->steps[0]->expectedKind);
    expect($failure->expectedState->equals($fixture->scenarios[0]->steps[0]->expectedState))->toBeTrue();
    expect($failure->observedKind)->toBeNull();
    expect($failure->observedState)->toBeNull();
    expect($failure->observedError)->toContain('RuntimeException')->toContain('simulated implementation crash');
    expect($failure->replayCommand)->toBe("replay 42 {$fixture->scenarios[0]->name} 0");
    expect($failure->describe())
        ->toContain('Seed: 42')
        ->toContain('Step: 0')
        ->toContain('Observed: error=RuntimeException: simulated implementation crash')
        ->toContain('Replay: replay 42');

});
