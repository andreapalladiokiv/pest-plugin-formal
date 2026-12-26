<?php

declare(strict_types=1);

use Pest\Formal\Refund\Outcome;
use Pest\Formal\Refund\RefundHistory;
use Pest\Formal\Refund\RefundHistoryComparator;
use Pest\Formal\Refund\RefundHistoryConformance;
use Pest\Formal\Refund\RefundHistoryShrinker;
use Pest\Formal\Refund\RefundMachine;
use Pest\Formal\Refund\RefundRequest;
use Pest\Formal\Refund\RefundSnapshotStore;
use Pest\Formal\Refund\RefundStep;
use Pest\Formal\Stateful\HistoryCommand;
use Pest\Formal\Stateful\HistoryFailure;
use Pest\Formal\Tests\Support\Tools;

require_once __DIR__ . '/../../examples/refund/src/RefundService.php';
require_once __DIR__ . '/../../examples/refund/src/DuplicateIdRefundService.php';
require_once __DIR__ . '/../../examples/refund/src/CounterDriftRefundService.php';
require_once __DIR__ . '/../../examples/refund/src/MutatedSnapshotStore.php';

use Example\Refund\CounterDriftRefundService;
use Example\Refund\DuplicateIdRefundService;
use Example\Refund\MutatedSnapshotStore;
use Example\Refund\RefundService;

function historyExamplePath(): string
{
    return Tools::root() . '/examples/refund/histories/duplicate-failing.json';
}

function runExampleReplay(string $variant, string $historyPath): \Symfony\Component\Process\Process
{
    return Tools::run([
        PHP_BINARY,
        Tools::root() . '/examples/refund/replay-history.php',
        '--history=' . $historyPath,
        '--variant=' . $variant,
        '--autoload=' . Tools::root() . '/vendor/autoload.php',
    ], Tools::root(), 60);
}

it('compares live execution, replay and snapshot restoration at generated split points', function (): void {
    $history = RefundHistory::fromFile(historyExamplePath());
    $comparator = new RefundHistoryComparator();

    $correct = $comparator->compare($history, new RefundService());
    expect($correct->isSuccessful())->toBeTrue($correct->describe());
    expect($correct->splitPoints)->toBe([0, 1, 2, 3]);
    expect($correct->summary())->toContain('agree at 4 generated split point(s) 0..3');
    expect($correct->livePath->finalState->refunded)->toBe(350);
    expect($correct->replayPath->finalState->refunded)->toBe(350);

    $duplicate = $comparator->compare($history, new DuplicateIdRefundService());
    expect($duplicate->isSuccessful())->toBeFalse();
    expect($duplicate->liveReplayDifference)->toContain('step 2');
    expect($duplicate->describe())->toContain('replay kind=processed');

    $counter = $comparator->compare($history, new CounterDriftRefundService());
    expect($counter->isSuccessful())->toBeFalse();
    expect($counter->describe())->toContain('refunded=250; replay kind=processed refunded=251');

    $snapshot = $comparator->compare($history, new RefundService(), new MutatedSnapshotStore());
    expect($snapshot->isSuccessful())->toBeFalse();
    expect($snapshot->firstFailingSplit()?->split)->toBe(0);
    expect($snapshot->describe())->toContain('Snapshot split 0')
        ->toContain('live refunded=0');

    $customSplits = $comparator->compare($history, new RefundService(), null, [3, 1]);
    expect($customSplits->splitPoints)->toBe([1, 3]);
    expect($customSplits->isSuccessful())->toBeTrue();
    expect(fn() => $comparator->compare($history, new RefundService(), null, [9]))
        ->toThrow(InvalidArgumentException::class, 'Invalid split point');
});

it('shrinks a failing history while maintaining valid command dependencies and reproduces it from disk', function (): void {
    $history = RefundHistory::fromFile(historyExamplePath());
    $detector = static fn(RefundHistory $candidate): ?HistoryFailure => (new RefundHistoryConformance())->detect(
        $candidate,
        new DuplicateIdRefundService(),
    );

    $result = (new RefundHistoryShrinker())->shrink($history, $detector);
    expect($result->original->keys())->toBe(['c1', 'c2', 'c3']);
    expect($result->minimized->keys())->toBe(['c1', 'c3']);
    expect($result->minimized->commands[1]->dependsOn)->toBe(['c1']);
    expect($result->removedCount())->toBe(1);
    expect($result->failure->signature)->toBe('conformance:declinedDuplicate->processed');
    expect($result->describe())->toContain('2 command(s)')
        ->toContain('preserved failure');

    $directory = Tools::buildDirectory('history-shrink');
    $savedPath = $directory . '/minimized.json';
    $result->saveTo($savedPath);
    expect(is_file($savedPath))->toBeTrue();
    $reloaded = RefundHistory::fromFile($savedPath);
    expect($reloaded->toArray())->toBe($result->minimized->toArray());
    expect($reloaded->commands[1]->dependsOn)->toBe(['c1']);

    $process = runExampleReplay('duplicate-id', $savedPath);
    $output = $process->getOutput() . $process->getErrorOutput();
    expect($process->getExitCode())->toBe(1, $output);
    expect($output)->toContain('commands=2')
        ->toContain('Divergence reproduced');

    $correct = runExampleReplay('correct', $savedPath);
    expect($correct->getExitCode())->toBe(0, $correct->getOutput() . $correct->getErrorOutput());
});

it('requires exact refund history format and version fields', function (): void {
    $valid = [
        'format' => RefundHistory::FORMAT,
        'version' => RefundHistory::VERSION,
        'captured' => '1000',
        'commands' => [],
    ];
    expect(RefundHistory::fromArray($valid)->toArray())->toMatchArray([
        'format' => RefundHistory::FORMAT,
        'version' => RefundHistory::VERSION,
    ]);

    $missingFormat = $valid;
    unset($missingFormat['format']);
    $missingVersion = $valid;
    unset($missingVersion['version']);

    $invalidFormats = [
        $missingFormat,
        [...$valid, 'format' => null],
        [...$valid, 'format' => 1],
        [...$valid, 'format' => ['pest-formal-refund-history']],
        [...$valid, 'format' => 'other-format'],
    ];

    foreach ($invalidFormats as $data) {
        expect(fn() => RefundHistory::fromArray($data))
            ->toThrow(InvalidArgumentException::class, 'refund history format');
    }

    $invalidVersions = [
        $missingVersion,
        [...$valid, 'version' => null],
        [...$valid, 'version' => '1'],
        [...$valid, 'version' => 1.0],
        [...$valid, 'version' => 2],
    ];

    foreach ($invalidVersions as $data) {
        expect(fn() => RefundHistory::fromArray($data))
            ->toThrow(InvalidArgumentException::class, 'refund history version');
    }
});

it('rejects invalid dependency declarations and preserves dependencies during candidate shrinking', function (): void {
    expect(fn() => RefundHistory::fromArray([
        'format' => RefundHistory::FORMAT,
        'version' => RefundHistory::VERSION,
        'captured' => '1000',
        'commands' => [
            [
                'key' => 'c1',
                'command' => RefundMachine::submitCommand(1, 100)->toArray(),
                'outcome' => 'processed',
                'dependencies' => ['later'],
            ],
            [
                'key' => 'later',
                'command' => RefundMachine::submitCommand(2, 100)->toArray(),
                'outcome' => 'processed',
                'dependencies' => [],
            ],
        ],
    ]))->toThrow(InvalidArgumentException::class, 'depends on missing or later command later');

    expect(fn() => new RefundHistory(1000, [
        new HistoryCommand('a', RefundMachine::submitCommand(1, 100), 'processed', ['b']),
        new HistoryCommand('b', RefundMachine::submitCommand(2, 100), 'processed'),
    ]))->toThrow(InvalidArgumentException::class, 'depends on missing or later command b');

    expect(fn() => (new RefundHistoryShrinker())->shrink(
        new RefundHistory(1000, [new HistoryCommand('only', RefundMachine::submitCommand(1, 100), 'processed')]),
        static fn(RefundHistory $candidate): ?HistoryFailure => null,
    ))->toThrow(InvalidArgumentException::class, 'does not reproduce a failure');
});

it('detects deliberate snapshot, duplicate-id and counter mutations without external services', function (): void {
    $historyPath = historyExamplePath();

    foreach (['duplicate-id', 'counter', 'snapshot'] as $variant) {
        $process = runExampleReplay($variant, $historyPath);
        $output = $process->getOutput() . $process->getErrorOutput();
        expect($process->getExitCode())->toBe(1, $output);
        expect($output)->toContain('Divergence reproduced');
    }

    $correct = runExampleReplay('correct', $historyPath);
    expect($correct->getExitCode())->toBe(0, $correct->getOutput() . $correct->getErrorOutput());
    expect($correct->getOutput())->toContain('No divergence');

    $state = RefundMachine::initialState(1000);
    $normalStore = new RefundSnapshotStore();
    $snapshot = $normalStore->capture($state);
    expect($normalStore->restore($snapshot)->equals($state))->toBeTrue();

    $mutatedStore = new MutatedSnapshotStore();
    $restored = $mutatedStore->restore($snapshot);
    expect($restored->refunded)->toBe(1);
    expect($restored->equals($state))->toBeFalse();

    $steps = [new RefundStep(new RefundRequest(1, 100), Outcome::Processed)];
    $replayer = new \Pest\Formal\Refund\RefundReplayer($mutatedStore);
    $split = $replayer->atSplit(1000, $steps, 0, new RefundService());
    expect($split->restored->refunded)->toBe(1);
    expect($split->finalState()->refunded)->toBe(101);

    $missingDeclineHistory = new RefundHistory(1000, [
        new HistoryCommand('a', RefundMachine::submitCommand(1, 200), 'processed'),
        new HistoryCommand('b', RefundMachine::submitCommand(2, 100), 'declined'),
        new HistoryCommand('c', RefundMachine::submitCommand(3, 50), 'missing'),
        new HistoryCommand('d', RefundMachine::submitCommand(3, 50), 'processed'),
        new HistoryCommand('e', RefundMachine::submitCommand(1, 200), 'processed', ['a']),
    ]);
    $report = (new RefundHistoryComparator())->compare($missingDeclineHistory, new RefundService());
    expect($report->isSuccessful())->toBeTrue($report->describe());
    expect($report->splitPoints)->toBe([0, 1, 2, 3, 4, 5]);
    expect($report->livePath->finalState->refunded)->toBe(250);
    expect(count($report->livePath->finalState->processed))->toBe(2);
    expect(count($report->livePath->finalState->declined))->toBe(1);
});

it('reports implementation exceptions during history conformance as structured HistoryFailure', function (): void {
    $history = RefundHistory::fromFile(historyExamplePath());
    $throwing = new class implements \Pest\Formal\Conformance\RefundImplementation {
        public function submit(
            \Pest\Formal\Refund\RefundState $state,
            \Pest\Formal\Refund\RefundRequest $request,
            \Pest\Formal\Refund\Outcome $outcome,
        ): \Pest\Formal\Conformance\RefundExecution {
            if ($request->id === 7) {
                throw new RuntimeException('simulated history crash');
            }

            return (new \Pest\Formal\Refund\RefundMachine())->submit($state, $request, $outcome);
        }
    };

    $failure = (new RefundHistoryConformance())->detect($history, $throwing);
    expect($failure)->not->toBeNull();
    expect($failure->step)->toBe(1);
    expect($failure->signature)->toContain('conformance:exception:processed');
    expect($failure->message)->toContain('RuntimeException')
        ->toContain('simulated history crash')
        ->toContain('expected kind=processed');
    expect($failure->details['expectedKind'])->toBe('processed');
    expect($failure->details['expectedState']['refunded'])->toBe('350');
    expect($failure->details['observedError'])->toContain('RuntimeException: simulated history crash');
    expect($failure->details['request'])->toBe(['id' => '7', 'amount' => '100']);
    expect($failure->details['outcome'])->toBe('processed');
    expect($failure->describe())->toContain('Step 1:')->toContain('simulated history crash');
});

it('reports an earlier step divergence before executing a later throwing step', function (): void {
    $history = new RefundHistory(1000, [
        new HistoryCommand('a', RefundMachine::submitCommand(1, 100), 'processed'),
        new HistoryCommand('b', RefundMachine::submitCommand(2, 100), 'processed'),
    ]);
    $implementation = new class implements \Pest\Formal\Conformance\RefundImplementation {
        public function submit(
            \Pest\Formal\Refund\RefundState $state,
            \Pest\Formal\Refund\RefundRequest $request,
            \Pest\Formal\Refund\Outcome $outcome,
        ): \Pest\Formal\Conformance\RefundExecution {
            if ($request->id === 1) {
                return new \Pest\Formal\Conformance\RefundExecution(
                    \Pest\Formal\Refund\StepKind::DeclinedByGateway,
                    $state,
                );
            }

            throw new RuntimeException('later step crash');
        }
    };

    $failure = (new RefundHistoryConformance())->detect($history, $implementation);
    expect($failure)->not->toBeNull();
    expect($failure->step)->toBe(0);
    expect($failure->signature)->toBe('conformance:processed->declinedByGateway');
    expect($failure->message)->toContain('observed kind=declinedByGateway')
        ->not->toContain('later step crash');
    expect($failure->details['observedKind'])->toBe('declinedByGateway');
});

it('preserves the original richer failure identity and refuses candidates with a different failure signature', function (): void {
    $history = new RefundHistory(1000, [
        new HistoryCommand('a1', RefundMachine::submitCommand(1, 100), 'processed'),
        new HistoryCommand('a2', RefundMachine::submitCommand(2, 100), 'processed'),
    ]);
    $detector = static function (RefundHistory $candidate): ?HistoryFailure {
        return new HistoryFailure(
            signature: 'conformance:same',
            message: 'original failure changed',
            step: 0,
            fingerprint: 'identity:' . implode(',', $candidate->keys()),
        );
    };

    $result = (new RefundHistoryShrinker())->shrink($history, $detector);
    expect($result->minimized->keys())->toBe(['a1', 'a2']);
    expect($result->removedCount())->toBe(0);
    expect($result->failure->signature)->toBe('conformance:same');
    expect($result->failure->identity())->toBe('identity:a1,a2');
    expect($result->attempts)->toBe(2);

    $historyA = new RefundHistory(1000, [
        new HistoryCommand('a1', RefundMachine::submitCommand(1, 250), 'processed'),
        new HistoryCommand('a2', RefundMachine::submitCommand(1, 250), 'processed'),
    ]);
    $historyB = new RefundHistory(1000, [
        new HistoryCommand('b1', RefundMachine::submitCommand(2, 200), 'processed'),
        new HistoryCommand('b2', RefundMachine::submitCommand(2, 200), 'processed'),
    ]);
    $failureA = (new RefundHistoryConformance())->detect($historyA, new DuplicateIdRefundService());
    $failureB = (new RefundHistoryConformance())->detect($historyB, new DuplicateIdRefundService());
    expect($failureA)->not->toBeNull();
    expect($failureB)->not->toBeNull();
    expect($failureA->signature)->toBe('conformance:declinedDuplicate->processed');
    expect($failureB->signature)->toBe($failureA->signature);
    expect($failureA->identity())->not->toBe($failureB->identity());
    expect($failureA->details['request'])->toBe(['id' => '1', 'amount' => '250']);
    expect($failureB->details['request'])->toBe(['id' => '2', 'amount' => '200']);
    expect($failureA->details['stateDelta']['refunded'])->toBe('250');
    expect($failureB->details['stateDelta']['refunded'])->toBe('200');

    expect(fn() => (new RefundHistoryShrinker())->shrink(
        $historyA,
        static fn(RefundHistory $candidate): ?HistoryFailure => (new RefundHistoryConformance())->detect(
            $candidate,
            new DuplicateIdRefundService(),
        ),
        preserveSignature: 'conformance:processed->declinedExceedsCap',
    ))->toThrow(InvalidArgumentException::class, 'does not match the original failure signature');
});
