<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/ManualRefundService.php';
require_once __DIR__ . '/../src/ManualRefundImplementation.php';

use Pest\Formal\Counterexample\MinimizationBudget;
use Pest\Formal\Refund\Scenario;
use Pest\Formal\Refund\ScenarioFixture;
use Pest\Formal\Refund\ScenarioStep;
use Pest\Formal\Witness\Witness;
use PestFormalManual\ManualRefundImplementation;

use function Pest\Formal\conform;
use function Pest\Formal\counterexample;
use function Pest\Formal\integer;
use function Pest\Formal\prove;

$packageRoot = dirname((new ReflectionClass(\Pest\Formal\Plugin::class))->getFileName(), 2);

prove('Manual.cap')
    ->in(__DIR__ . '/../lean')
    ->expect('2 + 2 = 4')
    ->timeout(120);

prove('non-negative stays non-negative')
    ->forAll(x: integer())
    ->assuming(
        fn($x)
            => $x >= 0,
    )
    ->that(
        fn($x)
            => $x >= 0,
    );

$property = require __DIR__ . '/../counterexample/property.php';
$witness = Witness::fromJson((string) file_get_contents(__DIR__ . '/../counterexample/witness.json'), $property);
$phpPredicate = require __DIR__ . '/../counterexample/predicate.php';

$replayCommand = sprintf(
    '%s %s replay --spec=%s --witness=%s --php=%s --budget=200',
    escapeshellarg(PHP_BINARY),
    escapeshellarg($packageRoot . '/bin/pest-formal'),
    escapeshellarg(__DIR__ . '/../counterexample/property.php'),
    escapeshellarg(__DIR__ . '/../counterexample/witness.json'),
    escapeshellarg(__DIR__ . '/../counterexample/predicate.php'),
);

counterexample(
    'manual off-by-one witness',
    $property,
    $witness,
    $phpPredicate,
    new MinimizationBudget(200),
    $replayCommand,
);

$fixturePath = __DIR__ . '/../scenarios/refund.json';
$scenarioFixture = ScenarioFixture::fromJson((string) file_get_contents($fixturePath));
$conformanceReplay = static function (int $seed, Scenario $scenario, ScenarioStep $step, ?string $path): string {
    return sprintf(
        '%s vendor/bin/pest --colors=never --filter=%s',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($scenario->name),
    );
};

conform(
    'manual refund scenarios',
    $scenarioFixture,
    new ManualRefundImplementation(),
    $fixturePath,
    $conformanceReplay,
);
