<?php

declare(strict_types=1);

use Example\Ledger\Account;
use Example\Ledger\Currency;
use Example\Ledger\DuplicateAcceptingLedger;
use Example\Ledger\Entry;
use Example\Ledger\InvalidLedgerContract;
use Example\Ledger\Ledger;
use Example\Ledger\LedgerHistory;
use Example\Ledger\LedgerMachine;
use Example\Ledger\LedgerMappingProvider;
use Example\Ledger\LedgerReplayer;
use Example\Ledger\LedgerSnapshot;
use Example\Ledger\LedgerState;
use Example\Ledger\LedgerStep;
use Example\Ledger\Money;
use Example\Ledger\PostingStatus;
use Example\Ledger\Transaction;
use Example\Ledger\TransferPolicy;
use Example\Ledger\TransferLimits;
use Pest\Formal\Contract\ContractRegistry;
use Pest\Formal\Contract\ContractSource;
use Pest\Formal\Domain\Contract\DomainContractValidator;
use Pest\Formal\Domain\DomainDefinitionException;
use Pest\Formal\Domain\ValueObjectLeanVerifier;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Domain\ValueObjectSemantics;
use Pest\Formal\Domain\ValueObjectValue;
use Pest\Formal\Stateful\ExplorationLimits;
use Pest\Formal\Stateful\InitialState;
use Pest\Formal\Stateful\StatefulEvent;
use Pest\Formal\Stateful\StatefulExplorer;
use Pest\Formal\Stateful\StatefulObligationVerifier;
use Pest\Formal\Stateful\StatefulScenarioGenerator;
use Pest\Formal\Stateful\StatefulSpecification;
use Symfony\Component\Process\Process;

use function Pest\Formal\contract;
use function Pest\Formal\domainContract;

require_once __DIR__ . '/../fixtures/InvalidLedgerContract.php';

beforeEach(function (): void {
    ContractRegistry::resetDefault();
});

function ledgerMappingRegistry(): ValueObjectMappingRegistry
{
    $registry = new ValueObjectMappingRegistry();
    (new LedgerMappingProvider())->register($registry);

    return $registry;
}

function ledgerHistoryPath(): string
{
    return __DIR__ . '/../histories/posting-lifecycle.json';
}

function runLedgerReplay(string $variant, string $historyPath): Process
{
    $process = new Process([
        PHP_BINARY,
        __DIR__ . '/../replay-ledger.php',
        '--history=' . $historyPath,
        '--variant=' . $variant,
    ]);
    $process->run();

    return $process;
}

function runLedgerPhpstan(string $config): array
{
    $process = new Process([
        PHP_BINARY,
        __DIR__ . '/../vendor/bin/phpstan',
        'analyse',
        '-c',
        $config,
        '--no-progress',
        '--error-format=json',
    ], __DIR__ . '/..');
    $process->run();

    return [
        'exit' => $process->getExitCode(),
        'json' => json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR),
        'output' => $process->getOutput() . $process->getErrorOutput(),
    ];
}

$ledgerRegistry = ledgerMappingRegistry();
domainContract(TransferPolicy::class, 'buildTransaction', $ledgerRegistry);

it('maps immutable Money, Entry and Transaction value objects and proves structural equality in Lean', function (): void {
    $registry = ledgerMappingRegistry();
    $registry->validate();
    $semantics = new ValueObjectSemantics($registry);

    $left = new Money(1000, Currency::USD);
    $same = new Money(1000, Currency::USD);
    $otherCurrency = new Money(1000, Currency::EUR);
    expect($left)->not->toBe($same);
    expect($semantics->equals($left, $same))->toBeTrue();
    expect($semantics->equals($left, $otherCurrency))->toBeFalse();

    $amount = ValueObjectValue::of($registry->require(Money::class), [
        'minorUnits' => 1000,
        'currency' => Currency::USD,
    ]);
    expect($semantics->fromObject($left)->equals($amount, $registry))->toBeTrue();

    $debit = new Entry(Account::Cash, new Money(2500, Currency::USD));
    $credit = new Entry(Account::Revenue, new Money(2500, Currency::USD));
    $transaction = new Transaction(7, $debit, $credit);
    $equivalent = new Transaction(7, $debit, $credit);
    expect($semantics->equals($transaction, $equivalent))->toBeTrue();

    expect(fn() => new Transaction(7, $debit, new Entry(Account::Revenue, new Money(2500, Currency::EUR))))
        ->toThrow(InvalidArgumentException::class, 'same amount and currency');
    expect(fn() => new Transaction(7, $debit, new Entry(Account::Cash, new Money(2500, Currency::USD))))
        ->toThrow(InvalidArgumentException::class, 'accounts must differ');

    try {
        ValueObjectValue::of($registry->require(Money::class), [
            'minorUnits' => '1000',
            'currency' => Currency::USD,
        ]);
        $this->fail('Expected strict int field validation to reject a numeric string.');
    } catch (DomainDefinitionException $exception) {
        expect($exception->reason)->toContain('Field minorUnits')->toContain('string is rejected');
        expect($exception->span->file)->toEndWith('examples/ledger/src/Money.php');
    }

    $base = __DIR__ . '/../build/value-object-lean';
    $report = (new ValueObjectLeanVerifier())->verify(
        $registry->require(Transaction::class),
        $registry,
        temporaryBaseDirectory: $base,
    );
    expect($report->isVerified())->toBeTrue($report->describe());
    expect(array_keys($report->resultsByType()))->toContain('Money', 'Entry', 'Transaction');
});

it('discovers Pest-declared and attribute contracts with equivalent source-spanned clauses', function (): void {
    $pestContract = contract(TransferLimits::class, 'remainingAfter')
        ->requires(
            fn($available, $amount)
                => 0 <= $available && 0 < $amount && $amount <= $available,
        )
        ->ensures(
            fn($r, $available, $amount)
                => $r === $available - $amount,
        )
        ->discover();

    expect($pestContract->hasDeclarations())->toBeTrue();
    expect($pestContract->isModelOnly())->toBeFalse();
    expect($pestContract->target())->toBe(TransferLimits::class . '::remainingAfter');
    expect($pestContract->sources)->toBe([ContractSource::Pest]);
    expect($pestContract->requires)->toHaveCount(1);
    expect($pestContract->ensures)->toHaveCount(1);
    expect($pestContract->requires[0]->format())->toBe('(((0 <= $available) && (0 < $amount)) && ($amount <= $available))');
    expect($pestContract->ensures[0]->format())->toBe('($this->remainingAfter($available, $amount) === ($available - $amount))');

    $registry = ledgerMappingRegistry();
    $validator = new DomainContractValidator($registry);
    $report = $validator->validate(TransferPolicy::class, 'buildTransaction');
    expect($report->isValid())->toBeTrue($report->describe());
    expect($report->clauseCount)->toBe(8);
    expect($report->parameters['debit']->describe())->toContain(Entry::class);
    expect($report->result?->describe())->toContain(Transaction::class);

    $debit = new Entry(Account::Cash, new Money(2500, Currency::USD));
    $credit = new Entry(Account::Revenue, new Money(2500, Currency::USD));
    $transaction = (new TransferPolicy())->buildTransaction(7, $debit, $credit);
    expect($transaction->id)->toBe(7);
    expect($transaction->debit)->toBe($debit);
    expect($transaction->credit)->toBe($credit);

    expect(fn() => (new TransferPolicy())->buildTransaction(0, $debit, $credit))
        ->toThrow(InvalidArgumentException::class, 'Transaction id must be positive.');
    expect(fn() => (new TransferPolicy())->buildTransaction(7, $debit, new Entry(Account::Cash, new Money(2500, Currency::USD))))
        ->toThrow(InvalidArgumentException::class, 'accounts must differ');
});

it('rejects misspelled fields, stale enum cases and incompatible operands with locations', function (): void {
    $validator = new DomainContractValidator(ledgerMappingRegistry());
    $cases = [
        ['staleEnumCase', 'stale_enum_case', 'Unknown enum case Example\\Ledger\\Currency::JPY; declared cases: USD, EUR.'],
        ['misspelledField', 'unknown_field', 'Unknown field minorUnit on value object Example\\Ledger\\Money; mapped fields: minorUnits, currency.'],
        ['incompatibleOperands', 'incompatible_operands', 'Operator === cannot combine integer and enum Example\\Ledger\\Currency (incompatible operand types).'],
    ];

    foreach ($cases as [$method, $code, $message]) {
        $report = $validator->validate(InvalidLedgerContract::class, $method);
        expect($report->isValid())->toBeFalse($method);
        expect($report->diagnostics)->toHaveCount(1, $method);
        expect($report->diagnostics[0]->code)->toBe($code);
        expect($report->diagnostics[0]->message)->toBe($message);
        expect($report->diagnostics[0]->span->file)->toEndWith('examples/ledger/fixtures/InvalidLedgerContract.php');
        expect($report->diagnostics[0]->span->startLine)->toBeGreaterThan(0);
        expect($report->describe())->toContain('InvalidLedgerContract.php:');
    }
});

it('validates the passing contract with the optional PHPStan rule and rejects the broken fixture', function (): void {
    $passing = runLedgerPhpstan('phpstan.neon');
    expect($passing['exit'])->toBe(0, $passing['output']);
    expect($passing['json']['totals']['file_errors'])->toBe(0);

    $invalid = runLedgerPhpstan('phpstan-invalid.neon');
    expect($invalid['exit'])->toBe(1, $invalid['output']);
    expect($invalid['json']['totals']['file_errors'])->toBe(3);

    $messages = $invalid['json']['files'][realpath(__DIR__ . '/../fixtures/InvalidLedgerContract.php')]['messages'];
    expect($messages)->toHaveCount(3);

    foreach (['Currency::JPY', 'Unknown field minorUnit', 'incompatible operand types'] as $needle) {
        expect(implode("\n", array_column($messages, 'message')))->toContain($needle);
    }
});

it('posts balanced transfers, rejects duplicates and catches the duplicate mutation from the CLI', function (): void {
    $history = LedgerHistory::fromFile(ledgerHistoryPath());
    $replayer = new LedgerReplayer(new Ledger());
    $path = $replayer->fullReplay($history->steps);

    expect(array_map(static fn($status): string => $status->value, $path->statuses()))->toBe([
        'posted',
        'posted',
        'declined_duplicate',
        'posted',
        'declined_same_account',
        'declined_invalid_amount',
    ]);
    expect($path->finalState()->balance(Account::Cash, Currency::USD))->toBe(3000);
    expect($path->finalState()->balance(Account::Receivable, Currency::USD))->toBe(2000);
    expect($path->finalState()->balance(Account::Revenue, Currency::USD))->toBe(-5000);
    expect($path->finalState()->balance(Account::Cash, Currency::EUR))->toBe(700);
    expect($path->finalState()->currencyTotal(Currency::USD))->toBe(0);
    expect($path->finalState()->currencyTotal(Currency::EUR))->toBe(0);
    expect(count($path->finalState()->transactions))->toBe(3);

    $mutant = new DuplicateAcceptingLedger();
    $mutantPath = (new LedgerReplayer($mutant))->fullReplay($history->steps);
    expect($mutantPath->results[2]->status)->toBe(PostingStatus::Posted);
    expect($mutantPath->finalState()->balance(Account::Cash, Currency::USD))->toBe(8000);
    expect(count($mutantPath->finalState()->transactions))->toBe(4);

    $correct = runLedgerReplay('correct', ledgerHistoryPath());
    $correctOutput = $correct->getOutput() . $correct->getErrorOutput();
    expect($correct->getExitCode())->toBe(0, $correctOutput);
    expect($correctOutput)->toContain('No divergence');

    $duplicate = runLedgerReplay('duplicate', ledgerHistoryPath());
    $duplicateOutput = $duplicate->getOutput() . $duplicate->getErrorOutput();
    expect($duplicate->getExitCode())->toBe(1, $duplicateOutput);
    expect($duplicateOutput)->toContain('step 2: expected status=declined_duplicate');
    expect($duplicateOutput)->toContain('observed status=posted');
    expect($duplicateOutput)->toContain('Divergence reproduced');
});

it('keeps snapshot restoration and suffix replay equivalent to full replay at every split', function (): void {
    $history = LedgerHistory::fromFile(ledgerHistoryPath());
    $replayer = new LedgerReplayer(new Ledger());
    $full = $replayer->fullReplay($history->steps);

    expect($replayer->fullReplay($history->steps)->statuses())->toBe($full->statuses());

    foreach (range(0, count($history->steps)) as $split) {
        $splitReplay = $replayer->atSplit($history->steps, $split);
        $prefixState = $split === 0 ? LedgerState::initial() : $full->results[$split - 1]->state;

        expect($splitReplay->restored->equals($prefixState))->toBeTrue("split {$split} restore");
        expect($splitReplay->finalState()->equals($full->finalState()))->toBeTrue("split {$split} suffix final state");
        expect($splitReplay->snapshot->equals(LedgerSnapshot::fromArray($splitReplay->snapshot->toArray())))->toBeTrue();
        expect($splitReplay->suffix->statuses())->toBe(array_map(
            static fn($result): PostingStatus => $result->status,
            array_slice($full->results, $split),
        ));
    }
});

it('emits a versioned verification report from the example check manifest with stable exit codes', function (): void {
    $cache = __DIR__ . '/../build/verification-cache';
    $process = new Process([
        PHP_BINARY,
        __DIR__ . '/../vendor/bin/pest-formal',
        'verify',
        '--manifest=checks.json',
        '--json',
        '--cache-dir=' . $cache,
    ], __DIR__ . '/..');
    $process->run();
    $output = $process->getOutput() . $process->getErrorOutput();
    expect($process->getExitCode())->toBe(0, $output);
    $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($report['schema'])->toBe('pest-formal-report');
    expect($report['version'])->toBe(1);
    expect($report['status'])->toBe('passed');
    expect($report['summary']['total'])->toBe(3);
    expect($report['summary']['passed'])->toBe(3);
    expect(array_column($report['checks'], 'evidenceKind'))
        ->toBe(['lean_proof', 'lean_proof', 'model_proof']);

    $empty = new Process([
        PHP_BINARY,
        __DIR__ . '/../vendor/bin/pest-formal',
        'verify',
        '--manifest=checks.json',
        '--filter=no-such-check',
        '--json',
    ], __DIR__ . '/..');
    $empty->run();
    expect($empty->getExitCode())->toBe(3);
    expect(json_decode($empty->getOutput(), true, 512, JSON_THROW_ON_ERROR)['status'])->toBe('empty');
});

it('verifies the ledger stateful invariants with real Lean base and preservation obligations', function (): void {
    $history = LedgerHistory::fromFile(ledgerHistoryPath());
    $commands = array_map(
        static fn(LedgerStep $step) => LedgerMachine::command($step),
        array_slice($history->steps, 0, 4),
    );
    $specification = LedgerMachine::specification(LedgerState::initial(), $commands);
    $report = (new StatefulObligationVerifier(packageLeanDirectory: __DIR__ . '/../lean'))->verify(
        $specification,
        LedgerMachine::leanModel(),
        temporaryBaseDirectory: __DIR__ . '/../build/stateful-ledger-proof',
    );

    expect($report->isVerified())->toBeTrue($report->describe());
    expect($report->summary())->toContain('6/6 verified')->toContain('not bounded exploration');
    expect($report->generated->source)
        ->toContain('s.currencyTotal .usd = 0')
        ->toContain('s.ids.Nodup')
        ->toContain('s.balances currency account = sumJournal')
        ->not->toContain('True := trivial');
})->group('lean');

it('explores a stateful ledger property without violations and catches a duplicate-posting mutation', function (): void {
    $history = LedgerHistory::fromFile(ledgerHistoryPath());
    $commands = array_map(
        static fn(LedgerStep $step) => LedgerMachine::command($step),
        array_slice($history->steps, 0, 4),
    );
    $specification = LedgerMachine::specification(LedgerState::initial(), $commands);
    $explorer = new StatefulExplorer();
    $report = $explorer->explore($specification, new ExplorationLimits(maxSteps: 2, maxStates: 100));

    expect($report->isSuccessful())->toBeTrue($report->describe());
    expect($report->isProof())->toBeFalse();
    expect($report->summary())->toContain('Bounded exploration (not a proof)');
    expect($specification->invariants)->toHaveCount(3);
    expect(array_map(static fn($invariant): string => $invariant->name, $specification->invariants))->toBe([
        'balances_zero_sum',
        'transaction_ids_unique',
        'balanced_journal_matches_balances',
    ]);

    $scenarios = (new StatefulScenarioGenerator())->generate($specification, maxSteps: 2, maxScenarios: 12);
    expect($scenarios)->not->toBeEmpty();

    foreach ($scenarios as $scenario) {
        $state = LedgerState::initial();

        foreach ($scenario->trace->steps as $step) {
            $ledgerStep = LedgerMachine::stepFromCommand($step->command);
            $result = (new Ledger())->post($state, $ledgerStep->id, $ledgerStep->source, $ledgerStep->destination, $ledgerStep->amount);
            expect($result->status->value)->toBe(substr($step->events[0]->type, strlen(LedgerMachine::EVENT_PREFIX)));
            expect($result->state->equals($step->state))->toBeTrue();
            $state = $result->state;
        }
    }

    $mutated = new StatefulSpecification(
        name: 'ledger-accept-duplicate',
        initialStates: [new InitialState('initial', LedgerState::initial())],
        commands: array_values($commands),
        outcomes: ['requested'],
        admissible: static fn(mixed $state, $command): bool => $state instanceof LedgerState
            && LedgerMachine::admissible($state, $command),
        eventFor: static function (mixed $state, $command, string $outcome): array {
            if (! $state instanceof LedgerState) {
                throw new InvalidArgumentException('Expected LedgerState.');
            }

            return LedgerMachine::eventFor($state, $command, $outcome);
        },
        applyEvent: static function (mixed $state, StatefulEvent $event): LedgerState {
            if (! $state instanceof LedgerState) {
                throw new InvalidArgumentException('Expected LedgerState.');
            }

            if ($event->type === LedgerMachine::EVENT_PREFIX . 'declined_duplicate') {
                $stepData = $event->payload['step'] ?? null;
                if (! is_array($stepData)) {
                    throw new InvalidArgumentException('Missing duplicate step payload.');
                }
                $step = LedgerStep::fromArray($stepData);
                $transaction = new Transaction(
                    $step->id,
                    new Entry($step->destination, $step->amount),
                    new Entry($step->source, $step->amount),
                );

                return $state->withTransaction($transaction);
            }

            return LedgerMachine::applyEvent($state, $event);
        },
        invariants: LedgerMachine::invariants(),
    );

    $mutatedReport = $explorer->explore($mutated, new ExplorationLimits(maxSteps: 2, maxStates: 100));
    expect($mutatedReport->isSuccessful())->toBeFalse();
    expect($mutatedReport->violations[0]->invariant)->toBe('transaction_ids_unique');
    expect($mutatedReport->violations[0]->describe())->toContain('ledger.post');
});
