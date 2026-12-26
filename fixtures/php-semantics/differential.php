<?php

declare(strict_types=1);

/**
 * CI entry point for the integer differential suite.
 *
 * Environment:
 * - ARITHMETIC_MUTANT=none|rounding|bound (default none)
 * - ARITHMETIC_DISCREPANCY_FILE=<path> writes replayable discrepancy JSON
 */

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/src/ArithmeticModels.php';

use Pest\Formal\Arithmetic\ArithmeticDifferentialSuite;
use Pest\Formal\Arithmetic\PhpArithmeticModel;
use PestFormalFixture\PhpSemantics\Mutants\BoundMutationModel;
use PestFormalFixture\PhpSemantics\Mutants\RoundingDivisionModel;

$mutant = getenv('ARITHMETIC_MUTANT');
$mutant = is_string($mutant) && $mutant !== '' ? $mutant : 'none';
$model = match ($mutant) {
    'none' => new PhpArithmeticModel(),
    'rounding' => new RoundingDivisionModel(),
    'bound' => new BoundMutationModel(),
    default => throw new InvalidArgumentException("Unknown ARITHMETIC_MUTANT: {$mutant}"),
};

$suite = new ArithmeticDifferentialSuite($model);
$report = $suite->run();
$discrepancyFile = getenv('ARITHMETIC_DISCREPANCY_FILE');

if (is_string($discrepancyFile) && $discrepancyFile !== '') {
    $report->saveDiscrepancies($discrepancyFile);
}

echo $report->describe(), "\n";

if (is_string($discrepancyFile) && $discrepancyFile !== '') {
    echo 'Discrepancies saved: ', $discrepancyFile, "\n";
    echo 'Replay: ', $report->replayCommand($discrepancyFile), "\n";
}

exit($report->isClean() ? 0 : 1);
