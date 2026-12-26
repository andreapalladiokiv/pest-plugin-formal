<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Replay\PhpReplay;
use Pest\Formal\Smt\Z3Solver;

$integerBindings = static fn(string ...$names): array => array_map(
    static fn(string $name): VariableBinding => new VariableBinding($name, ExpressionType::Integer),
    $names,
);

$threeBindings = $integerBindings('x', 'y', 'z');

$trueProperty = (new PropertyParser())->parse(
    'true property',
    $integerBindings('x'),
    fn($x) => 0 <= $x && $x <= 10,
    fn($x) => $x <= 10,
);

$falseProperty = (new PropertyParser())->parse(
    'false property with unique off-by-one witness',
    $integerBindings('x'),
    fn($x) => 0 <= $x && $x <= 3,
    fn($x) => $x < 3,
);

$contradictoryProperty = (new PropertyParser())->parse(
    'contradictory assumptions',
    $integerBindings('x'),
    fn($x) => $x < 0 && 0 <= $x,
    fn($x) => $x === 0,
);

$timeoutProperty = (new PropertyParser())->parse(
    'timed-out linear query',
    $threeBindings,
    fn($x, $y, $z) => 0 <= $x && $x <= 100 && 0 <= $y && $y <= 100 && 0 <= $z && $z <= 100,
    fn($x, $y, $z) => $x + $y + $z < 300,
);

$solver = new Z3Solver();
$version = $solver->version();
$available = $version === Z3Solver::PINNED_VERSION;
$phpReplay = new PhpReplay();

$cases = [];

if ($available) {
    $definitions = [
        ['name' => 'true_property', 'property' => $trueProperty, 'timeout' => 5.0],
        ['name' => 'false_property', 'property' => $falseProperty, 'timeout' => 5.0],
        ['name' => 'contradictory', 'property' => $contradictoryProperty, 'timeout' => 5.0],
        ['name' => 'timeout', 'property' => $timeoutProperty, 'timeout' => 0.001],
    ];

    foreach ($definitions as $definition) {
        $started = microtime(true);
        $result = $solver->search($definition['property'], $definition['timeout']);
        $elapsedMs = round((microtime(true) - $started) * 1000, 3);

        $entry = [
            'name' => $definition['name'],
            'status' => $result->status->value,
            'solverVersion' => $result->solverVersion,
            'elapsedMs' => $elapsedMs,
            'hasCounterexample' => $result->hasCounterexample(),
            'isProof' => $result->isProof(),
            'message' => $result->message,
        ];

        if ($result->status->isCounterexample()) {
            $entry['assignments'] = $result->assignments;
            $entry['modelReplay'] = $result->modelReplay?->describe();

            if ($definition['name'] === 'false_property') {
                $phpOutcome = $phpReplay->replay(
                    $definition['property'],
                    $result->assignments,
                    fn($x) => ($x >= 0 && $x <= 3) ? ($x < 3) : true,
                );

                $entry['phpReplay'] = [
                    'classification' => $phpOutcome->classification->value,
                    'message' => $phpOutcome->message,
                ];
            }
        }

        $cases[] = $entry;
    }
}

echo json_encode([
    'solver' => [
        'name' => 'z3',
        'version' => $version,
        'pinnedVersion' => Z3Solver::PINNED_VERSION,
        'available' => $available,
        'binary' => $solver->resolveBinary(),
    ],
    'cases' => $cases,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
