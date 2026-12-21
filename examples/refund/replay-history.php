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

require_once __DIR__.'/src/RefundService.php';
require_once __DIR__.'/src/DuplicateIdRefundService.php';
require_once __DIR__.'/src/CounterDriftRefundService.php';
require_once __DIR__.'/src/MutatedSnapshotStore.php';

use Example\Refund\CounterDriftRefundService;
use Example\Refund\DuplicateIdRefundService;
use Example\Refund\MutatedSnapshotStore;
use Example\Refund\RefundService;
use Pest\Formal\Conformance\RefundImplementation;
use Pest\Formal\Refund\RefundHistory;
use Pest\Formal\Refund\RefundHistoryComparator;
use Pest\Formal\Refund\RefundHistoryConformance;
use Pest\Formal\Refund\RefundSnapshotStore;

$options = getopt('', ['history:', 'variant:']);

if (! is_array($options)) {
    fwrite(STDERR, "Unable to parse replay options.\n");
    exit(2);
}

$historyPath = (string) ($options['history'] ?? '');
$variant = (string) ($options['variant'] ?? 'correct');

if ($historyPath === '' || ! is_file($historyPath)) {
    fwrite(STDERR, "Usage: replay-history.php --history=<file.json> [--variant=correct|duplicate-id|counter|snapshot]\n");
    exit(2);
}

$history = RefundHistory::fromFile($historyPath);
$implementation = match ($variant) {
    'correct' => new RefundService,
    'duplicate-id' => new DuplicateIdRefundService,
    'counter' => new CounterDriftRefundService,
    'snapshot' => new RefundService,
    default => throw new RuntimeException("Unknown variant: {$variant}"),
};
$snapshots = $variant === 'snapshot' ? new MutatedSnapshotStore : new RefundSnapshotStore;

$report = (new RefundHistoryComparator)->compare($history, $implementation, $snapshots);
$failure = (new RefundHistoryConformance)->detect($history, $implementation);

echo "Replay history=".basename($historyPath)." variant={$variant} captured={$history->captured} commands=".count($history->commands)."\n";
echo $report->summary()."\n";

if (! $report->isSuccessful()) {
    echo $report->describe()."\n";
}

if ($failure !== null) {
    echo "Conformance failure: ".$failure->describe()."\n";
}

if (! $report->isSuccessful() || $failure !== null) {
    echo "Divergence reproduced\n";
    exit(1);
}

echo "No divergence\n";
exit(0);
