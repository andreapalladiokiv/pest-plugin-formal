#!/usr/bin/env php
<?php

declare(strict_types=1);

$autoloadCandidates = [
    __DIR__.'/vendor/autoload.php',
    dirname(__DIR__, 2).'/vendor/autoload.php',
];

$autoloaded = false;

foreach ($autoloadCandidates as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        $autoloaded = true;

        break;
    }
}

if (! $autoloaded) {
    fwrite(STDERR, "Unable to locate Composer autoloader. Run composer install first.\n");
    exit(2);
}

use Example\Orders\OrderScenarioRunner;
use Example\Orders\OrderService;
use Example\Orders\TerminalAllowingOrderService;

$options = getopt('', ['fixture:', 'variant:']);

if (! is_array($options)) {
    fwrite(STDERR, "Unable to parse options.\n");
    exit(2);
}

$fixturePath = (string) ($options['fixture'] ?? 'scenarios/order-lifecycle.json');
$variant = (string) ($options['variant'] ?? 'correct');

if (! is_file($fixturePath)) {
    $candidate = __DIR__.'/'.$fixturePath;
    if (is_file($candidate)) {
        $fixturePath = $candidate;
    }
}

$service = match ($variant) {
    'correct' => new OrderService,
    'terminal-mutation' => new TerminalAllowingOrderService,
    default => throw new RuntimeException("Unknown variant: {$variant}"),
};

$runner = new OrderScenarioRunner;
$fixture = $runner->loadFixture($fixturePath);
$report = $runner->run($fixture, $service, $fixturePath, $variant);

echo "Order replay fixture=".basename($fixturePath)." variant={$variant} scenarios=".count($fixture['scenarios'])."\n";
echo $report->describe()."\n";

if (! $report->isSuccessful()) {
    echo "Divergence reproduced\n";
    exit(1);
}

echo "No divergence\n";
exit(0);
