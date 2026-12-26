<?php

declare(strict_types=1);

use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Replay\PhpReplay;
use Pest\Formal\Replay\ReplayClassification;
use Pest\Formal\Smt\SmtStatus;
use Pest\Formal\Smt\Z3Solver;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationStatus;

require_once __DIR__ . '/../../fixtures/php-semantics/src/ArithmeticMethods.php';

function smtFalseProperty(): Pest\Formal\Dsl\PropertySpecification
{
    return (new PropertyParser())->parse(
        'off by one',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x) => 0 <= $x && $x <= 3,
        fn($x) => $x < 3,
    );
}

function writeFakeSolver(string $name, string $body): string
{
    $directory = Tools::buildDirectory('smt-fakes-' . $name);
    $path = $directory . '/' . $name;
    file_put_contents($path, "#!/bin/sh\n{$body}\n");
    chmod($path, 0o755);

    return $path;
}

function pinnedZ3Binary(): ?string
{
    $binary = (new Z3Solver())->resolveBinary();

    if ($binary === null || (new Z3Solver())->version() !== Z3Solver::PINNED_VERSION) {
        return null;
    }

    return $binary;
}

it('resolves Z3 only from constructor, FORMAL_Z3_BINARY or PATH and has no default binary constant', function (): void {
    expect((new ReflectionClass(Z3Solver::class))->hasConstant('DEFAULT_BINARY'))->toBeFalse();

    $directory = Tools::buildDirectory('smt-resolution');
    $emptyBin = $directory . '/empty-bin';
    $pathBin = $directory . '/bin';
    Tools::ensureDirectory($emptyBin);
    Tools::ensureDirectory($pathBin);
    $envSolver = $directory . '/env-z3';
    $constructorSolver = $directory . '/constructor-z3';
    $pathSolver = $pathBin . '/z3';

    foreach ([$envSolver, $constructorSolver, $pathSolver] as $script) {
        file_put_contents($script, "#!/bin/sh\nexit 0\n");
        chmod($script, 0o755);
    }

    $originalEnv = getenv('FORMAL_Z3_BINARY');
    $originalPath = getenv('PATH');

    try {
        putenv('FORMAL_Z3_BINARY');
        putenv('PATH=' . $emptyBin);
        expect((new Z3Solver())->resolveBinary())->toBeNull();

        putenv('FORMAL_Z3_BINARY=' . $envSolver);
        expect((new Z3Solver())->resolveBinary())->toBe(realpath($envSolver));
        expect((new Z3Solver(binary: $constructorSolver))->resolveBinary())->toBe(realpath($constructorSolver));

        putenv('FORMAL_Z3_BINARY');
        putenv('PATH=' . $pathBin . PATH_SEPARATOR . (is_string($originalPath) && $originalPath !== '' ? $originalPath : '/usr/bin:/bin'));
        expect((new Z3Solver())->resolveBinary())->toBe(realpath($pathSolver));

        putenv('FORMAL_Z3_BINARY=/nonexistent/pest-formal/z3');
        expect((new Z3Solver())->resolveBinary())->toBeNull();
    } finally {
        if (is_string($originalEnv) && $originalEnv !== '') {
            putenv('FORMAL_Z3_BINARY=' . $originalEnv);
        } else {
            putenv('FORMAL_Z3_BINARY');
        }

        if (is_string($originalPath) && $originalPath !== '') {
            putenv('PATH=' . $originalPath);
        } else {
            putenv('PATH');
        }
    }
});

it('benchmarks true, false, contradictory and timed-out properties with pinned Z3', function (): void {
    if (pinnedZ3Binary() === null) {
        $this->markTestSkipped('Pinned Z3 ' . Z3Solver::PINNED_VERSION . ' is not installed; set FORMAL_Z3_BINARY or add pinned z3 to PATH.');
    }

    $process = Tools::run([PHP_BINARY, Tools::root() . '/fixtures/smt/benchmark.php'], Tools::root(), 60);
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);

    $benchmark = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($benchmark['solver']['name'])->toBe('z3');
    expect($benchmark['solver']['version'])->toBe('4.13.4');
    expect($benchmark['solver']['pinnedVersion'])->toBe(Z3Solver::PINNED_VERSION);
    expect($benchmark['solver']['available'])->toBeTrue();

    $cases = [];

    foreach ($benchmark['cases'] as $case) {
        $cases[$case['name']] = $case;
    }

    expect(array_keys($cases))->toBe(['true_property', 'false_property', 'contradictory', 'timeout']);

    expect($cases['true_property']['status'])->toBe('unsat');
    expect($cases['true_property']['solverVersion'])->toBe('4.13.4');
    expect($cases['true_property']['hasCounterexample'])->toBeFalse();
    expect($cases['true_property']['isProof'])->toBeFalse();
    expect($cases['true_property']['message'])->toContain('not a Lean proof');

    expect($cases['false_property']['status'])->toBe('sat');
    expect($cases['false_property']['solverVersion'])->toBe('4.13.4');
    expect($cases['false_property']['hasCounterexample'])->toBeTrue();
    expect($cases['false_property']['isProof'])->toBeFalse();
    expect($cases['false_property']['assignments'])->toBe(['x' => 3]);
    expect($cases['false_property']['modelReplay'])->toContain('model violation');
    expect($cases['false_property']['phpReplay']['classification'])->toBe('model_violation');

    expect($cases['contradictory']['status'])->toBe('contradictory');
    expect($cases['contradictory']['hasCounterexample'])->toBeFalse();
    expect($cases['contradictory']['isProof'])->toBeFalse();

    expect($cases['timeout']['status'])->toBe('timeout');
    expect($cases['timeout']['solverVersion'])->toBe('4.13.4');
    expect($cases['timeout']['hasCounterexample'])->toBeFalse();
    expect($cases['timeout']['isProof'])->toBeFalse();
});

it('reports unavailable without a proof when pinned Z3 is absent from the benchmark', function (): void {
    $process = Tools::run(
        [PHP_BINARY, Tools::root() . '/fixtures/smt/benchmark.php'],
        Tools::root(),
        60,
        ['FORMAL_Z3_BINARY' => '/nonexistent/pest-formal/z3'],
    );
    $output = $process->getOutput() . $process->getErrorOutput();

    expect($process->getExitCode())->toBe(0, $output);
    $benchmark = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($benchmark['solver']['available'])->toBeFalse();
    expect($benchmark['solver']['version'])->toBeNull();
    expect($benchmark['solver']['pinnedVersion'])->toBe(Z3Solver::PINNED_VERSION);
    expect($benchmark['cases'])->toBe([]);
});

it('replays candidate inputs against declared semantics and distinguishes PHP divergence and failure', function (): void {
    $property = smtFalseProperty();
    $replay = new PhpReplay();

    $agrees = $replay->replay($property, ['x' => 3], fn($x) => ($x >= 0 && $x <= 3) ? ($x < 3) : true);
    expect($agrees->classification)->toBe(ReplayClassification::ModelViolation);
    expect($agrees->isConfirmedRefutation())->toBeTrue();
    expect($agrees->phpValue)->toBeFalse();
    expect($agrees->modelReplay->isModelViolation())->toBeTrue();

    $diverges = $replay->replay($property, ['x' => 3], fn($x) => true);
    expect($diverges->classification)->toBe(ReplayClassification::PhpDivergence);
    expect($diverges->isConfirmedRefutation())->toBeFalse();
    expect($diverges->modelReplay->isModelViolation())->toBeTrue();
    expect($diverges->message)->toContain('PHP diverges from the model');

    $stale = $replay->replay($property, ['x' => 2], fn($x) => false);
    expect($stale->classification)->toBe(ReplayClassification::ModelFailure);
    expect($stale->isModelFailure())->toBeTrue();
    expect($stale->isConfirmedRefutation())->toBeFalse();

    $incomplete = $replay->replay($property, [], fn($x) => false);
    expect($incomplete->classification)->toBe(ReplayClassification::ModelFailure);
    expect($incomplete->message)->toContain('Missing assignment');

    $boundary = (new PropertyParser())->parse(
        'subtraction boundary',
        [new VariableBinding('a', ExpressionType::Integer), new VariableBinding('b', ExpressionType::Integer)],
        fn($a, $b) => $b === 1,
        fn($a, $b) => $a - $b < $a - 2,
    );
    $method = new PestFormalFixture\PhpSemantics\SubtractionMethod();
    $phpFailure = $replay->replay(
        $boundary,
        ['a' => PHP_INT_MIN, 'b' => 1],
        fn($a, $b) => $method->sub($a, $b) < $a - 2,
    );
    expect($phpFailure->classification)->toBe(ReplayClassification::PhpFailure);
    expect($phpFailure->isPhpFailure())->toBeTrue();
    expect($phpFailure->modelReplay->isModelViolation())->toBeTrue();
    expect($phpFailure->phpError)->toContain('TypeError');
    expect($phpFailure->message)->toContain('declared model semantics still shows a violation');
});

it('rejects a solver candidate that does not replay as a model violation', function (): void {
    $solver = writeFakeSolver('fake-model', <<<'SH'
if [ "$1" = "--version" ]; then echo "Z3 version 4.13.4 - 64 bit"; exit 0; fi
if grep -q 'get-value' "$1"; then
  printf 'sat\n((v0_x 0))\n'
else
  printf 'sat\n(:reason-unknown "")\nsat\n(:reason-unknown "")\n'
fi
SH);

    $result = (new Z3Solver(binary: $solver))->search(smtFalseProperty());

    expect($result->status)->toBe(SmtStatus::ModelFailure);
    expect($result->hasCounterexample())->toBeFalse();
    expect($result->isProof())->toBeFalse();
    expect($result->assignments)->toBe(['x' => 0]);
    expect($result->modelReplay?->isModelViolation())->toBeFalse();
    expect((string) $result->message)->toContain('did not refute the declared semantics');
});

it('returns timeout and version mismatch instead of a proof or counterexample', function (): void {
    $hanging = writeFakeSolver('fake-hang', <<<'SH'
if [ "$1" = "--version" ]; then echo "Z3 version 4.13.4 - 64 bit"; exit 0; fi
sleep 5
SH);
    $started = microtime(true);
    $timeout = (new Z3Solver(binary: $hanging, timeoutSeconds: 0.2))->search(smtFalseProperty());
    $elapsed = microtime(true) - $started;

    expect($timeout->status)->toBe(SmtStatus::Timeout);
    expect($timeout->hasCounterexample())->toBeFalse();
    expect($timeout->isProof())->toBeFalse();
    expect($elapsed)->toBeLessThan(3.0);

    $mismatch = writeFakeSolver('fake-old', <<<'SH'
if [ "$1" = "--version" ]; then echo "Z3 version 4.12.0 - 64 bit"; exit 0; fi
exit 1
SH);
    $wrong = (new Z3Solver(binary: $mismatch))->search(smtFalseProperty());

    expect($wrong->status)->toBe(SmtStatus::Unavailable);
    expect($wrong->solverVersion)->toBe('4.12.0');
    expect($wrong->hasCounterexample())->toBeFalse();
    expect($wrong->message)->toContain('required pinned 4.13.4');
});

it('resolves relative Z3 binaries to absolute paths for version checks and temporary-directory searches', function (): void {
    $directory = Tools::buildDirectory('smt-relative');
    $script = $directory . '/fake-relative-z3';
    file_put_contents($script, "#!/bin/sh\nif [ \"\$1\" = \"--version\" ]; then echo \"Z3 version 4.13.4 - 64 bit\"; exit 0; fi\nprintf 'sat\\nunsat\\n'\n");
    chmod($script, 0o755);

    $original = getcwd();

    if (! is_string($original)) {
        throw new RuntimeException('Unable to determine current working directory.');
    }

    chdir($directory);

    try {
        $solver = new Z3Solver(binary: './fake-relative-z3');
        expect($solver->resolveBinary())->toBe(realpath($script));
        expect($solver->version())->toBe(Z3Solver::PINNED_VERSION);

        $result = $solver->search(smtFalseProperty());
        expect($result->status)->toBe(SmtStatus::Unsat);
        expect($result->solverVersion)->toBe(Z3Solver::PINNED_VERSION);
    } finally {
        chdir($original);
    }
});

it('keeps Lean verification usable when the solver is absent', function (): void {
    $solver = new Z3Solver(binary: '/nonexistent/pest-formal/z3');
    $result = $solver->search(smtFalseProperty());

    expect($result->status)->toBe(SmtStatus::Unavailable);
    expect($result->hasCounterexample())->toBeFalse();
    expect($result->isProof())->toBeFalse();
    expect($result->message)->toContain('Z3 binary is not installed');
    expect($result->message)->toContain('Lean proofs are unaffected');

    $lean = (new TheoremVerifier())->verify(
        new LeanProject(Tools::root(), 'Formal.Basic'),
        'Formal.smoke',
        '2 + 2 = 4',
    );

    expect($lean->status)->toBe(VerificationStatus::Verified, $lean->describe());
    expect($lean->isVerified())->toBeTrue();
})->group('lean');

it('replays declared enum assignments as actual PHP enum cases in typed predicates', function (): void {
    require_once __DIR__ . '/../../fixtures/domain/PaymentState.php';

    $property = (new PropertyParser())->parse(
        'pending state is not pending',
        [Pest\Formal\Dsl\VariableDeclaration::finiteEnum(PestFormalFixture\Domain\PaymentState::class)->bind('state')],
        fn($state) => $state === PestFormalFixture\Domain\PaymentState::Pending,
        fn($state) => $state !== PestFormalFixture\Domain\PaymentState::Pending,
    );
    $replay = new PhpReplay();

    $agrees = $replay->replay(
        $property,
        ['state' => PestFormalFixture\Domain\PaymentState::Pending],
        fn(PestFormalFixture\Domain\PaymentState $state): bool => $state !== PestFormalFixture\Domain\PaymentState::Pending,
    );
    expect($agrees->classification)->toBe(ReplayClassification::ModelViolation);
    expect($agrees->isConfirmedRefutation())->toBeTrue();
    expect($agrees->phpValue)->toBeFalse();
    expect($agrees->assignments)->toBe(['state' => PestFormalFixture\Domain\PaymentState::class . '::Pending']);

    $diverges = $replay->replay(
        $property,
        ['state' => PestFormalFixture\Domain\PaymentState::Pending],
        fn(PestFormalFixture\Domain\PaymentState $state): bool => true,
    );
    expect($diverges->classification)->toBe(ReplayClassification::PhpDivergence);
    expect($diverges->phpValue)->toBeTrue();

    $fails = $replay->replay(
        $property,
        ['state' => PestFormalFixture\Domain\PaymentState::Pending],
        function (PestFormalFixture\Domain\PaymentState $state): bool {
            throw new RuntimeException('typed enum predicate failure');
        },
    );
    expect($fails->classification)->toBe(ReplayClassification::PhpFailure);
    expect($fails->phpError)->toContain('RuntimeException')->toContain('typed enum predicate failure');
    expect($fails->modelReplay->isModelViolation())->toBeTrue();
});
