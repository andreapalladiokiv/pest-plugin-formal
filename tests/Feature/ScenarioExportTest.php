<?php

declare(strict_types=1);

use Pest\Formal\Refund\Outcome;
use Pest\Formal\Refund\ScenarioExporter;
use Pest\Formal\Refund\ScenarioFixture;
use Pest\Formal\Refund\StepKind;
use Pest\Formal\SelfVerification\SelfVerificationExporter;
use Pest\Formal\Tests\Support\Tools;

function fixtureSeedPath(int $seed): string
{
    return Tools::root() . "/fixtures/refund/scenarios/seed-{$seed}.json";
}

it('exports identical deterministic JSON for the same seed and matches reviewed fixtures', function (): void {
    $exporter = new ScenarioExporter();

    $first = $exporter->exportJson(42, 8);
    $second = $exporter->exportJson(42, 8);
    $zero = $exporter->exportJson(0, 8);

    expect($second)->toBe($first);
    expect($zero)->not->toBe($first);
    expect($first)->toBe((string) file_get_contents(fixtureSeedPath(42)));
    expect($zero)->toBe((string) file_get_contents(fixtureSeedPath(0)));
    expect(ScenarioExporter::DEFAULT_STEPS)->toBe(8);
    expect(ScenarioExporter::MAX_STEPS)->toBe(64);
})->group('lean');

it('produces versioned fixtures with the required shape and ordered replay steps', function (): void {
    $fixture = ScenarioFixture::fromJson((string) file_get_contents(fixtureSeedPath(42)));

    expect($fixture->version)->toBe(1);
    expect(ScenarioFixture::VERSION)->toBe(1);
    expect($fixture->seed)->toBe(42);
    expect($fixture->bounds->maxSeed)->toBe(PHP_INT_MAX);
    expect($fixture->bounds->maxSteps)->toBe(64);
    expect($fixture->bounds->seededCapturedMin)->toBe(1000);
    expect($fixture->bounds->seededCapturedMax)->toBe(10000);

    $names = array_map(static fn($scenario): string => $scenario->name, $fixture->scenarios);
    expect($names)->toContain(
        'exact-balance',
        'one-over',
        'duplicate-id',
        'decline',
        'retry-after-missing',
        'invalid-amount',
        'large-integers',
        'seeded-42',
    );

    $decoded = json_decode((string) file_get_contents(fixtureSeedPath(42)), true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['format'])->toBe(ScenarioFixture::FORMAT);
    expect($decoded['seed'])->toBe('42');

    foreach ($fixture->scenarios as $scenario) {
        expect($scenario->initialState->refunded)->toBe(0);
        expect($scenario->initialState->processed)->toBe([]);
        expect($scenario->initialState->declined)->toBe([]);

        foreach ($scenario->steps as $position => $step) {
            expect($step->index)->toBe($position);
            $rawStep = $decoded['scenarios'][array_search($scenario->name, $names, true)]['steps'][$position];
            expect($rawStep['request']['id'])->toBeString();
            expect($rawStep['request']['amount'])->toBeString();
            expect($rawStep['expectedState']['captured'])->toBeString();
            expect($rawStep['expectedState']['refunded'])->toBeString();
            expect($step->expectedState->captured)->toBe($scenario->initialState->captured);
            expect($step->expectedState->refunded)->toBeGreaterThanOrEqual(0);
            expect($step->expectedState->refunded)->toBeLessThanOrEqual($step->expectedState->captured);
        }
    }
});

it('covers exact balance, one over, duplicate id, decline, retry after missing, invalid amounts and large integers', function (): void {
    $fixture = ScenarioFixture::fromJson((string) file_get_contents(fixtureSeedPath(42)));

    $exact = $fixture->scenario('exact-balance');
    $exactLast = $exact->steps[array_key_last($exact->steps)];
    expect($exactLast->expectedKind)->toBe(StepKind::Processed);
    expect($exactLast->expectedState->refunded)->toBe($exactLast->expectedState->captured);
    expect($exactLast->expectedState->captured)->toBe(1000);

    $oneOver = $fixture->scenario('one-over');
    expect($oneOver->steps[1]->expectedKind)->toBe(StepKind::DeclinedExceedsCap);
    expect($oneOver->steps[1]->outcome)->toBe(Outcome::Processed);
    expect($oneOver->steps[1]->request->amount)->toBe(401);
    expect($oneOver->steps[1]->expectedState->equals($oneOver->steps[0]->expectedState))->toBeTrue();
    expect($oneOver->steps[2]->expectedKind)->toBe(StepKind::Processed);
    expect($oneOver->steps[2]->expectedState->refunded)->toBe(1000);

    $duplicate = $fixture->scenario('duplicate-id');
    expect($duplicate->steps[0]->expectedKind)->toBe(StepKind::Processed);
    expect($duplicate->steps[1]->expectedKind)->toBe(StepKind::DeclinedDuplicate);
    expect($duplicate->steps[1]->expectedState->refunded)->toBe(250);
    expect(count($duplicate->steps[1]->expectedState->processed))->toBe(1);

    $decline = $fixture->scenario('decline');
    expect($decline->steps[0]->outcome)->toBe(Outcome::Declined);
    expect($decline->steps[0]->expectedKind)->toBe(StepKind::DeclinedByGateway);
    expect($decline->steps[0]->expectedState->refunded)->toBe(0);
    expect(count($decline->steps[0]->expectedState->declined))->toBe(1);
    expect(count($decline->steps[0]->expectedState->processed))->toBe(0);
    expect($decline->steps[1]->expectedKind)->toBe(StepKind::Processed);
    expect($decline->steps[1]->expectedState->refunded)->toBe(300);

    $retry = $fixture->scenario('retry-after-missing');
    expect($retry->steps[0]->outcome)->toBe(Outcome::Missing);
    expect($retry->steps[0]->expectedKind)->toBe(StepKind::MissingOutcome);
    expect($retry->steps[0]->expectedState->refunded)->toBe(0);
    expect($retry->steps[0]->expectedState->processed)->toBe([]);
    expect($retry->steps[1]->outcome)->toBe(Outcome::Processed);
    expect($retry->steps[1]->expectedKind)->toBe(StepKind::Processed);
    expect($retry->steps[1]->expectedState->refunded)->toBe(100);
    expect(count($retry->steps[1]->expectedState->processed))->toBe(1);

    $invalid = $fixture->scenario('invalid-amount');
    expect($invalid->steps[0]->request->amount)->toBe(0);
    expect($invalid->steps[1]->request->amount)->toBe(-5);
    expect($invalid->steps[0]->expectedKind)->toBe(StepKind::DeclinedInvalidAmount);
    expect($invalid->steps[1]->expectedKind)->toBe(StepKind::DeclinedInvalidAmount);
    expect($invalid->steps[1]->expectedState->equals($invalid->initialState))->toBeTrue();

    $large = $fixture->scenario('large-integers');
    expect($large->initialState->captured)->toBe(9007199254740993);
    expect($large->steps[0]->expectedKind)->toBe(StepKind::Processed);
    expect($large->steps[0]->expectedState->refunded)->toBe(9007199254740992);
    expect($large->steps[1]->expectedKind)->toBe(StepKind::DeclinedExceedsCap);
    expect($large->steps[1]->expectedState->equals($large->steps[0]->expectedState))->toBeTrue();

    $raw = (string) file_get_contents(fixtureSeedPath(42));
    expect($raw)->toContain('"captured":"9007199254740993"');
    expect($raw)->toContain('"refunded":"9007199254740992"');
    expect($raw)->not->toContain('9.007199254740992E+15');
    expect(json_encode($large->toArray(), JSON_THROW_ON_ERROR))->toContain('"captured":"9007199254740993"');

    $roundTripped = ScenarioFixture::fromArray($fixture->toArray());
    expect($roundTripped->toArray())->toBe($fixture->toArray());
});

it('validates exporter bounds and round-trips seeded scenarios', function (): void {
    $exporter = new ScenarioExporter();

    expect(fn() => $exporter->export(-1))->toThrow(InvalidArgumentException::class, 'Seed must be non-negative');
    expect(fn() => $exporter->export(1, 0))->toThrow(InvalidArgumentException::class, 'between 1 and 64');
    expect(fn() => $exporter->export(1, 65))->toThrow(InvalidArgumentException::class, 'between 1 and 64');

    $fixture = $exporter->export(7, 4);
    $seeded = $fixture->scenario('seeded-7');
    expect(count($seeded->steps))->toBe(4);
    expect($seeded->initialState->captured)->toBeGreaterThanOrEqual(1000);
    expect($seeded->initialState->captured)->toBeLessThanOrEqual(10000);

    foreach ($seeded->steps as $step) {
        expect($step->request->id)->toBeGreaterThanOrEqual(1);
        expect($step->request->id)->toBeLessThanOrEqual(8);
        expect($step->expectedState->refunded)->toBeLessThanOrEqual($step->expectedState->captured);
    }
})->group('lean');

it('builds package Lean models before exporting from a clean project without prebuilt .lake output', function (): void {
    $project = Tools::buildDirectory('scenario-export-clean') . '/package';
    Tools::ensureDirectory($project);

    foreach (['lakefile.toml', 'lean-toolchain'] as $file) {
        copy(Tools::root() . '/' . $file, $project . '/' . $file);
    }

    Tools::copyDirectory(Tools::root() . '/lean', $project . '/lean');
    expect(is_dir($project . '/.lake'))->toBeFalse();

    $scenarios = (new ScenarioExporter(projectDirectory: $project))->export(7, 4);
    expect($scenarios->version)->toBe(1);
    expect($scenarios->seed)->toBe(7);
    expect($scenarios->scenario('seeded-7'))->not->toBeNull();

    $selfVerification = (new SelfVerificationExporter(projectDirectory: $project))->export();
    expect($selfVerification->version)->toBe(1);
    expect($selfVerification->translationSamples)->toHaveCount(4);
    expect($selfVerification->reportingSamples)->toHaveCount(17);
})->group('lean');
