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

use Example\Ledger\DuplicateAcceptingLedger;
use Example\Ledger\Ledger;
use Example\Ledger\LedgerHistory;
use Example\Ledger\LedgerReplayer;
use Example\Ledger\LedgerState;

$options = getopt('', ['history:', 'variant:']);

if (! is_array($options)) {
    fwrite(STDERR, "Unable to parse options.\n");
    exit(2);
}

$historyPath = (string) ($options['history'] ?? '');
$variant = (string) ($options['variant'] ?? 'correct');

if ($historyPath === '' || ! is_file($historyPath)) {
    fwrite(STDERR, "Usage: replay-ledger.php --history=<file.json> [--variant=correct|duplicate]\n");
    exit(2);
}

$history = LedgerHistory::fromFile($historyPath);
$ledger = match ($variant) {
    'correct' => new Ledger,
    'duplicate' => new DuplicateAcceptingLedger,
    default => throw new RuntimeException("Unknown variant: {$variant}"),
};

$replayer = new LedgerReplayer($ledger);
$path = $replayer->fullReplay($history->steps);
$expected = (new LedgerReplayer(new Ledger))->fullReplay($history->steps);

echo "Replay history=".basename($historyPath)." variant={$variant} steps=".count($history->steps)."\n";
echo 'Statuses: '.implode(', ', array_map(static fn ($status): string => $status->value, $path->statuses()))."\n";

$diverged = null;

foreach ($path->results as $index => $result) {
    $expectedResult = $expected->results[$index] ?? null;

    if ($expectedResult === null
        || $result->status !== $expectedResult->status
        || ! $result->state->equals($expectedResult->state)) {
        $diverged = sprintf(
            'step %d: expected status=%s balances=%s; observed status=%s balances=%s',
            $index,
            $expectedResult?->status->value ?? '<missing>',
            json_encode($expectedResult?->state->toArray()['balances'] ?? [], JSON_THROW_ON_ERROR),
            $result->status->value,
            json_encode($result->state->toArray()['balances'], JSON_THROW_ON_ERROR),
        );

        break;
    }
}

if ($diverged !== null) {
    echo "Divergence: {$diverged}\n";
    echo "Divergence reproduced\n";
    exit(1);
}

foreach (range(0, count($history->steps)) as $split) {
    $splitReplay = $replayer->atSplit($history->steps, $split);
    $prefixState = $split === 0 ? LedgerState::initial() : $path->results[$split - 1]->state;

    if (! $splitReplay->restored->equals($prefixState)
        || ! $splitReplay->finalState()->equals($path->finalState())) {
        echo "Snapshot divergence at split {$split}\n";
        echo "Divergence reproduced\n";
        exit(1);
    }
}

echo 'Balances: '.json_encode($path->finalState()->toArray()['balances'], JSON_THROW_ON_ERROR)."\n";
echo "No divergence\n";
exit(0);
