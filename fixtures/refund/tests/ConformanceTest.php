<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/RefundService.php';
require_once __DIR__ . '/../src/OffByOneRefundService.php';
require_once __DIR__ . '/../src/DeclinedAccountingRefundService.php';
require_once __DIR__ . '/../src/FixtureRefundImplementation.php';

use Pest\Formal\Refund\Scenario;
use Pest\Formal\Refund\ScenarioFixture;
use Pest\Formal\Refund\ScenarioStep;
use PestFormalFixture\Refund\DeclinedAccountingRefundService;
use PestFormalFixture\Refund\FixtureRefundImplementation;
use PestFormalFixture\Refund\OffByOneRefundService;
use PestFormalFixture\Refund\RefundService;

use function Pest\Formal\conform;
use function Pest\Formal\prove;

$packageRoot = dirname((string) (new ReflectionClass(\Pest\Formal\Plugin::class))->getFileName(), 2);

prove('Formal.Refund.reachable_cap')
    ->in($packageRoot)
    ->module('Formal.Refund');

$variant = getenv('REFUND_VARIANT') ?: 'correct';

$service = match ($variant) {
    'off-by-one' => new OffByOneRefundService(),
    'declined-accounting' => new DeclinedAccountingRefundService(),
    'correct' => new RefundService(),
    default => throw new RuntimeException("Unknown REFUND_VARIANT: {$variant}"),
};

$fixturePath = __DIR__ . '/../scenarios/seed-42.json';
$fixture = ScenarioFixture::fromJson((string) file_get_contents($fixturePath));
$implementation = new FixtureRefundImplementation($service);

$replayCommand = function (int $seed, Scenario $scenario, ScenarioStep $step, ?string $path) use ($variant): string {
    return sprintf(
        '%s %s --variant=%s --fixture=%s --scenario=%s --step=%d',
        escapeshellarg(PHP_BINARY),
        escapeshellarg(__DIR__ . '/../replay.php'),
        escapeshellarg($variant),
        escapeshellarg($path ?? __DIR__ . '/../scenarios/seed-42.json'),
        escapeshellarg($scenario->name),
        $step->index,
    );
};

conform('refund scenarios', $fixture, $implementation, $fixturePath, $replayCommand);
