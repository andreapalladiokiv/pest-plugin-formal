<?php

declare(strict_types=1);

use Example\Refund\CounterDriftRefundService;
use Example\Refund\DuplicateIdRefundService;
use Example\Refund\MutatedSnapshotStore;
use Example\Refund\RefundService;
use Pest\Formal\Refund\RefundHistory;
use Pest\Formal\Refund\RefundHistoryComparator;
use Pest\Formal\Refund\RefundHistoryConformance;
use Pest\Formal\Refund\RefundHistoryShrinker;
use Pest\Formal\Refund\RefundSnapshotStore;
use Pest\Formal\Stateful\HistoryFailure;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/../src/RefundService.php';
require_once __DIR__ . '/../src/DuplicateIdRefundService.php';
require_once __DIR__ . '/../src/CounterDriftRefundService.php';
require_once __DIR__ . '/../src/MutatedSnapshotStore.php';

function exampleHistoryPath(): string
{
    return __DIR__ . '/../histories/duplicate-failing.json';
}

function exampleRunReplay(string $variant, string $historyPath): Process
{
    $process = new Process([
        PHP_BINARY,
        __DIR__ . '/../replay-history.php',
        '--history=' . $historyPath,
        '--variant=' . $variant,
    ]);
    $process->run();

    return $process;
}

it('accepts a correct refund implementation across live, replay and snapshot paths', function (): void {
    $history = RefundHistory::fromFile(exampleHistoryPath());
    $report = (new RefundHistoryComparator())->compare($history, new RefundService());

    expect($report->isSuccessful())->toBeTrue($report->describe());
    expect($report->splitPoints)->toBe([0, 1, 2, 3]);
    expect($report->summary())->toContain('agree at 4 generated split point(s) 0..3');
    expect((new RefundHistoryConformance())->detect($history, new RefundService()))->toBeNull();

    $process = exampleRunReplay('correct', exampleHistoryPath());
    expect($process->getExitCode())->toBe(0, $process->getOutput() . $process->getErrorOutput());
    expect($process->getOutput())->toContain('No divergence');
});

it('detects duplicate-id, counter and snapshot mutations without external services', function (): void {
    $history = RefundHistory::fromFile(exampleHistoryPath());

    $duplicate = (new RefundHistoryComparator())->compare($history, new DuplicateIdRefundService());
    expect($duplicate->isSuccessful())->toBeFalse();
    expect($duplicate->describe())->toContain('replay kind=processed');

    $counter = (new RefundHistoryComparator())->compare($history, new CounterDriftRefundService());
    expect($counter->isSuccessful())->toBeFalse();
    expect($counter->describe())->toContain('refunded=250; replay kind=processed refunded=251');

    $snapshot = (new RefundHistoryComparator())->compare(
        $history,
        new RefundService(),
        new MutatedSnapshotStore(),
    );
    expect($snapshot->isSuccessful())->toBeFalse();
    expect($snapshot->describe())->toContain('Snapshot split 0');

    foreach (['duplicate-id', 'counter', 'snapshot'] as $variant) {
        $process = exampleRunReplay($variant, exampleHistoryPath());
        $output = $process->getOutput() . $process->getErrorOutput();
        expect($process->getExitCode())->toBe(1, $output);
        expect($output)->toContain('Divergence reproduced');
    }
});

it('shrinks a failing trace while preserving command dependencies and replays it from disk', function (): void {
    $history = RefundHistory::fromFile(exampleHistoryPath());
    $detector = static fn(RefundHistory $candidate): ?HistoryFailure => (new RefundHistoryConformance())->detect(
        $candidate,
        new DuplicateIdRefundService(),
    );
    $result = (new RefundHistoryShrinker())->shrink($history, $detector);

    expect($result->minimized->keys())->toBe(['c1', 'c3']);
    expect($result->minimized->commands[1]->dependsOn)->toBe(['c1']);
    expect($result->removedCount())->toBe(1);
    expect($result->failure->step)->toBe(1);
    expect($result->describe())->toContain('preserved failure');

    $build = __DIR__ . '/../build';
    if (! is_dir($build)) {
        mkdir($build, 0o777, true);
    }

    $saved = $build . '/minimized-duplicate.json';
    $result->saveTo($saved);
    expect(is_file($saved))->toBeTrue();

    $reloaded = RefundHistory::fromFile($saved);
    expect($reloaded->toArray())->toBe($result->minimized->toArray());

    $process = exampleRunReplay('duplicate-id', $saved);
    $output = $process->getOutput() . $process->getErrorOutput();
    expect($process->getExitCode())->toBe(1, $output);
    expect($output)->toContain('commands=2');
    expect($output)->toContain('Divergence reproduced');

    $correct = exampleRunReplay('correct', $saved);
    expect($correct->getExitCode())->toBe(0, $correct->getOutput() . $correct->getErrorOutput());
});

it('propagates snapshot restoration checks through RefundSnapshotStore', function (): void {
    $state = RefundHistory::fromFile(exampleHistoryPath())->initialState();
    $store = new RefundSnapshotStore();
    $snapshot = $store->capture($state);

    expect($store->restore($snapshot)->equals($state))->toBeTrue();
});
