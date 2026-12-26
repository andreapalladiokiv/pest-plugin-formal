<?php

declare(strict_types=1);

use Pest\Formal\Counterexample\MinimizationBudget;
use Pest\Formal\Witness\Witness;

use function Pest\Formal\counterexample;

$property = require __DIR__ . '/../property.php';
$witness = Witness::fromJson((string) file_get_contents(__DIR__ . '/../witness.json'), $property);
$phpPredicate = require __DIR__ . '/../predicate.php';
$packageRoot = dirname((new ReflectionClass(\Pest\Formal\Plugin::class))->getFileName(), 2);

$replayCommand = sprintf(
    '%s %s minimize --spec=%s --witness=%s --php=%s --budget=200',
    escapeshellarg(PHP_BINARY),
    escapeshellarg($packageRoot . '/bin/pest-formal'),
    escapeshellarg(__DIR__ . '/../property.php'),
    escapeshellarg(__DIR__ . '/../witness.json'),
    escapeshellarg(__DIR__ . '/../predicate.php'),
);

counterexample(
    'refund off-by-one witness',
    $property,
    $witness,
    $phpPredicate,
    new MinimizationBudget(200),
    $replayCommand,
);
