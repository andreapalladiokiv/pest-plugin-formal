#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/src/RefundService.php';
require_once __DIR__ . '/src/OffByOneRefundService.php';
require_once __DIR__ . '/src/DeclinedAccountingRefundService.php';
require_once __DIR__ . '/src/FixtureRefundImplementation.php';

use Pest\Formal\Refund\ScenarioFixture;
use PestFormalFixture\Refund\DeclinedAccountingRefundService;
use PestFormalFixture\Refund\FixtureRefundImplementation;
use PestFormalFixture\Refund\OffByOneRefundService;
use PestFormalFixture\Refund\RefundService;

$options = getopt('', ['variant:', 'fixture:', 'scenario:', 'step:']);

if (! is_array($options)) {
    fwrite(STDERR, "Unable to parse replay options.\n");
    exit(2);
}

$variant = (string) ($options['variant'] ?? 'correct');
$fixturePath = (string) ($options['fixture'] ?? '');
$scenarioName = (string) ($options['scenario'] ?? '');
$stepNumber = isset($options['step']) ? (int) $options['step'] : 0;

$service = match ($variant) {
    'off-by-one' => new OffByOneRefundService(),
    'declined-accounting' => new DeclinedAccountingRefundService(),
    'correct' => new RefundService(),
    default => throw new RuntimeException("Unknown variant: {$variant}"),
};

$fixture = ScenarioFixture::fromJson((string) file_get_contents($fixturePath));
$scenario = $fixture->scenario($scenarioName);
$implementation = new FixtureRefundImplementation($service);
$state = $scenario->initialState;

foreach ($scenario->steps as $step) {
    $execution = $implementation->submit($state, $step->request, $step->outcome);

    if ($step->index === $stepNumber) {
        $expected = json_encode(['kind' => $step->expectedKind->value, 'state' => $step->expectedState->toArray()], JSON_THROW_ON_ERROR);
        $observed = json_encode(['kind' => $execution->kind->value, 'state' => $execution->state->toArray()], JSON_THROW_ON_ERROR);

        echo "Replay seed={$fixture->seed} variant={$variant} scenario={$scenarioName} step={$stepNumber}\n";
        echo "Expected: {$expected}\n";
        echo "Observed: {$observed}\n";

        if ($execution->kind !== $step->expectedKind || ! $execution->state->equals($step->expectedState)) {
            echo "Divergence reproduced\n";
            exit(1);
        }

        echo "No divergence at requested step\n";
        exit(0);
    }

    $state = $execution->state;
}

fwrite(STDERR, "Step {$stepNumber} not found in scenario {$scenarioName}.\n");
exit(2);
