<?php

declare(strict_types=1);

use Pest\Formal\Lean\DeclarationKind;
use Pest\Formal\Lean\DiagnosticClassifier;
use Pest\Formal\Lean\DiagnosticSeverity;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Lean\LeanRunner;
use Pest\Formal\Lean\LeanRunStatus;
use Pest\Formal\Lean\ProcessRunner;
use Symfony\Component\Process\ExecutableFinder;
use Pest\Formal\Tests\Support\Tools;

uses()->group('lean');

function runnerFixture(string $name): string
{
    return Tools::root() . '/tests/Fixtures/lean-runner/' . $name;
}

function copyRunnerFixture(string $name, string $destination): string
{
    Tools::copyDirectory(runnerFixture($name), $destination);

    return $destination;
}

it('builds a declaration in a project path containing spaces', function (): void {
    $base = Tools::buildDirectory('runner-spaces');
    $projectDirectory = copyRunnerFixture('ok', $base . '/project with spaces');
    $tempDirectory = $base . '/temporary files';
    Tools::ensureDirectory($tempDirectory);

    $runner = new LeanRunner();
    $result = $runner->run(
        new LeanProject($projectDirectory, 'RunnerOk', timeoutSeconds: 120, tempDirectory: $tempDirectory),
        'RunnerOk.complete',
        '2 + 2 = 4',
    );

    expect($result->status)->toBe(LeanRunStatus::Success, $result->message ?? $result->output());
    expect($result->isSuccess())->toBeTrue();
    expect($result->inspection)->not->toBeNull();
    expect($result->inspection?->kind)->toBe(DeclarationKind::Theorem);
    expect($result->inspection?->proposition)->toContain('2 + 2 = 4');
    expect($result->inspection?->statementMatches)->toBeTrue();
    expect($result->inspection?->expectedError)->toBeNull();
    expect($result->diagnostics)->toBe([]);
});


it('elaborates expected propositions without the driver open namespaces for name-colliding types (#52)', function (): void {
    $base = Tools::buildDirectory('runner-collision');
    $projectDirectory = copyRunnerFixture('collision', $base . '/collision');
    $project = new LeanProject($projectDirectory, 'Collision', timeoutSeconds: 120);
    $runner = new LeanRunner();

    $verified = $runner->run($project, 'expr_refl', '∀ e : Expr, e.n = e.n');
    expect($verified->status)->toBe(LeanRunStatus::Success, $verified->message ?? $verified->output());
    expect($verified->inspection?->statementMatches)->toBeTrue();
    expect($verified->inspection?->expectedError)->toBeNull();

    $invalid = $runner->run($project, 'expr_refl', '∀ e : Expr, e.missing = e.missing');
    expect($invalid->status)->toBe(LeanRunStatus::Success, $invalid->message ?? $invalid->output());
    expect($invalid->inspection?->statementMatches)->toBeNull();
    expect($invalid->inspection?->expectedError)->not->toBeNull();
    expect($invalid->inspection?->expectedError)->not->toContain('Ambiguous term');
});

it('captures source locations from elaboration failures', function (): void {
    $base = Tools::buildDirectory('runner-broken');
    $projectDirectory = copyRunnerFixture('broken', $base . '/broken');

    $result = (new LeanRunner())->run(new LeanProject($projectDirectory, 'RunnerBroken'), 'RunnerBroken.complete');

    expect($result->status)->toBe(LeanRunStatus::ElaborationFailure);
    expect($result->diagnostics)->not->toBeEmpty();

    $diagnostic = $result->diagnostics[0];
    expect($diagnostic->severity)->toBe(DiagnosticSeverity::Error);
    expect($diagnostic->location->file)->toEndWith('RunnerBroken.lean');
    expect($diagnostic->location->line)->toBe(7);
    expect($diagnostic->location->column)->toBeGreaterThan(0);
    expect($diagnostic->format())->toContain('RunnerBroken.lean:7:');
});

it('distinguishes a missing toolchain from elaboration failure', function (): void {
    $base = Tools::buildDirectory('runner-missing-toolchain');
    $projectDirectory = copyRunnerFixture('ok', $base . '/project');

    $missingBinary = (new LeanRunner())->run(
        new LeanProject($projectDirectory, 'RunnerOk', lakeBinary: '/nonexistent/lean/lake'),
        'RunnerOk.complete',
    );

    expect($missingBinary->status)->toBe(LeanRunStatus::MissingToolchain);
    expect($missingBinary->message)->toContain('not found');

    unlink($projectDirectory . '/lean-toolchain');
    $missingToolchainFile = (new LeanRunner())->run(
        new LeanProject($projectDirectory, 'RunnerOk'),
        'RunnerOk.complete',
    );

    expect($missingToolchainFile->status)->toBe(LeanRunStatus::MissingToolchain);
    expect($missingToolchainFile->message)->toContain('lean-toolchain');
});

it('times out boundedly and kills child processes', function (): void {
    $base = Tools::buildDirectory('runner-timeout');
    $pidFile = $base . '/child.pid';
    $fixture = Tools::root() . '/tests/Fixtures/fake-toolchain';

    $started = microtime(true);
    $result = (new LeanRunner())->run(
        new LeanProject(
            directory: $fixture . '/project',
            module: 'Hang',
            leanBinary: $fixture . '/fake-lean',
            lakeBinary: $fixture . '/hang-lake',
            timeoutSeconds: 0.4,
            environment: ['PEST_FORMAL_HANG_PID_FILE' => $pidFile],
        ),
        'Hang.loop',
    );
    $elapsed = microtime(true) - $started;

    expect($result->status)->toBe(LeanRunStatus::Timeout);
    expect($elapsed)->toBeLessThan(5.0);
    expect(file_exists($pidFile))->toBeTrue();

    $childPid = (int) trim((string) file_get_contents($pidFile));
    expect($childPid)->toBeGreaterThan(0);

    $deadline = microtime(true) + 2.0;

    while (runnerProcessIsAlive($childPid) && microtime(true) < $deadline) {
        usleep(20_000);
    }

    expect(runnerProcessIsAlive($childPid))->toBeFalse();
});

it('isolates two projects that use identical module and declaration names', function (): void {
    $base = Tools::buildDirectory('runner-isolation');
    $projectA = copyRunnerFixture('isolation-a', $base . '/project-a');
    $projectB = copyRunnerFixture('isolation-b', $base . '/project-b');
    $runner = new LeanRunner();

    $resultA = $runner->run(new LeanProject($projectA, 'Isolation'), 'Isolation.fact', '2 + 2 = 4');
    $resultBMismatch = $runner->run(new LeanProject($projectB, 'Isolation'), 'Isolation.fact', '2 + 2 = 4');
    $resultB = $runner->run(new LeanProject($projectB, 'Isolation'), 'Isolation.fact', '3 + 3 = 6');

    expect($resultA->status)->toBe(LeanRunStatus::Success, $resultA->message ?? $resultA->output());
    expect($resultA->inspection?->proposition)->toContain('2 + 2 = 4');
    expect($resultA->inspection?->statementMatches)->toBeTrue();

    expect($resultBMismatch->status)->toBe(LeanRunStatus::Success, $resultBMismatch->message ?? $resultBMismatch->output());
    expect($resultBMismatch->inspection?->proposition)->toContain('3 + 3 = 6');
    expect($resultBMismatch->inspection?->statementMatches)->toBeFalse();

    expect($resultB->status)->toBe(LeanRunStatus::Success, $resultB->message ?? $resultB->output());
    expect($resultB->inspection?->statementMatches)->toBeTrue();
});

function runnerProcessIsAlive(int $pid): bool
{
    $proc = "/proc/{$pid}/stat";

    if (is_file($proc)) {
        $stat = (string) file_get_contents($proc);

        if (preg_match('/\)\s+Z\s/', $stat) === 1) {
            return false;
        }
    }

    if (function_exists('posix_kill')) {
        return @posix_kill($pid, 0);
    }

    return file_exists($proc);
}

it('resolves relative executables against the project cwd rather than the PHP cwd', function (): void {
    $base = Tools::buildDirectory('runner-relative-executable');
    $phpCwd = $base . '/cwd';
    $project = $base . '/project';
    Tools::ensureDirectory($phpCwd . '/bin');
    Tools::ensureDirectory($project . '/bin');
    file_put_contents($phpCwd . '/bin/fake', "#!/bin/sh\necho CWD\n");
    file_put_contents($project . '/bin/fake', "#!/bin/sh\necho PROJECT\n");
    chmod($phpCwd . '/bin/fake', 0o755);
    chmod($project . '/bin/fake', 0o755);
    $originalCwd = getcwd();

    try {
        chdir($phpCwd);
        $runner = new ProcessRunner();

        expect($runner->resolveExecutable('bin/fake', $project))
            ->toBe(realpath($project . '/bin/fake'));

        $outcome = $runner->run(['bin/fake'], $project, 5.0);
        expect($outcome->started)->toBeTrue($outcome->error ?? '');
        expect($outcome->exitCode)->toBe(0, $outcome->stderr);
        expect(trim($outcome->stdout))->toBe('PROJECT');

        unlink($project . '/bin/fake');
        $missing = $runner->run(['bin/fake'], $project, 5.0);
        expect($missing->started)->toBeFalse();
        expect($missing->error)->toContain('Executable not found');

        $relativeFinder = new class extends ExecutableFinder {
            public function find(string $name, ?string $default = null, array $extraDirs = []): ?string
            {
                return 'bin/' . $name;
            }
        };
        expect((new ProcessRunner($relativeFinder))->resolveExecutable('relative-tool'))->toBeNull();
    } finally {
        chdir($originalCwd);
    }
});

it('classifies killed, I/O and unrecognized build failures as process failures', function (): void {
    $base = Tools::buildDirectory('runner-process-failures');
    $project = copyRunnerFixture('ok', $base . '/project');
    $runner = new ProcessRunner();
    $realLake = $runner->resolveExecutable('lake', Tools::root());
    $realLean = $runner->resolveExecutable('lean', Tools::root());
    expect($realLake)->not->toBeNull();
    expect($realLean)->not->toBeNull();

    $cases = [
        'killed' => "#!/bin/sh\nkill -9 \$\$\n",
        'io-error' => "#!/bin/sh\necho 'error: no space left on device' >&2\nexit 1\n",
        'unrecognized' => "#!/bin/sh\necho 'error: unexpected wrapper failure' >&2\nexit 1\n",
    ];

    foreach ($cases as $name => $script) {
        $wrapper = $base . '/' . $name . '-lake';
        file_put_contents($wrapper, $script);
        chmod($wrapper, 0o755);

        $result = (new LeanRunner())->run(
            new LeanProject(
                directory: $project,
                module: 'RunnerOk',
                leanBinary: (string) $realLean,
                lakeBinary: $wrapper,
            ),
            'RunnerOk.complete',
        );

        expect($result->status)->toBe(LeanRunStatus::ProcessFailure, $name . ': ' . ($result->message ?? ''));
        expect($result->message)->toContain('process failed');
    }
});

it('classifies source diagnostics independently of dangerous names and paths', function (): void {
    $base = Tools::buildDirectory('runner-dangerous-names');
    $projectDirectory = $base . '/killed/file system/permission_denied';
    Tools::ensureDirectory($projectDirectory . '/lean');
    file_put_contents($projectDirectory . '/lean-toolchain', "leanprover/lean4:v4.37.1\n");
    file_put_contents(
        $projectDirectory . '/lakefile.toml',
        "name = \"killed\"\nversion = \"0.1.0\"\ndefaultTargets = [\"file_system\"]\n\n[[lean_lib]]\nname = \"file_system\"\nsrcDir = \"lean\"\n",
    );
    file_put_contents(
        $projectDirectory . '/lean/file_system.lean',
        "namespace file_system\n\ntheorem permission_denied : 2 + 2 = 5 := by\n  exact killed\n\nend file_system\n",
    );

    $result = (new LeanRunner())->run(new LeanProject($projectDirectory, 'file_system'), 'file_system.permission_denied');

    expect($result->status)->toBe(LeanRunStatus::ElaborationFailure, $result->message ?? $result->output());
    expect($result->diagnostics)->not->toBeEmpty();
    expect($result->diagnostics[0]->message)->toContain('killed');
})->group('lean');

it('keeps real environment failures as process failures even when source diagnostics are present', function (): void {
    $base = Tools::buildDirectory('runner-environment-with-diagnostics');
    $project = copyRunnerFixture('broken', $base . '/project');
    $classes = [
        'no-space' => "error: no space left on device\n",
        'permission-denied' => "error: permission denied\n",
        'io-error' => "error: input/output error\n",
        'killed-message' => "Killed\n",
        'file-system' => "error: read-only file system\n",
    ];

    foreach ($classes as $name => $failureLine) {
        $wrapper = $base . '/' . $name . '-lake';
        $script = "#!/bin/sh\n"
            . "echo 'error: lean/RunnerBroken.lean:7:2: omega could not prove the goal:' >&2\n"
            . 'printf ' . escapeshellarg($failureLine) . " >&2\n"
            . "exit 1\n";
        file_put_contents($wrapper, $script);
        chmod($wrapper, 0o755);

        $result = (new LeanRunner())->run(
            new LeanProject(
                directory: $project,
                module: 'RunnerBroken',
                lakeBinary: $wrapper,
            ),
            'RunnerBroken.complete',
        );

        expect($result->status)->toBe(LeanRunStatus::ProcessFailure, $name . ': ' . ($result->message ?? ''));
        expect($result->message)->toContain('process failed');
    }
});

it('matches environment failure phrases only outside source diagnostics', function (): void {
    $classifier = new DiagnosticClassifier();

    expect($classifier->isEnvironmentFailure("a := v0_killed\npermission_denied file_system"))->toBeFalse();
    expect($classifier->isEnvironmentFailure("/tmp/killed/file system/project"))->toBeFalse();
    expect($classifier->isEnvironmentFailure(
        "error: lean/GeneratedObligation.lean:6:21: omega could not prove the goal:\nwhere\n a := killed\nSome required targets logged failures:\n- killed\n",
    ))->toBeFalse();
    expect($classifier->isEnvironmentFailure("error: no space left on device"))->toBeTrue();
    expect($classifier->isEnvironmentFailure("open('/tmp/file'): Permission denied"))->toBeTrue();
    expect($classifier->isEnvironmentFailure("Killed"))->toBeTrue();
    expect($classifier->isEnvironmentFailure("error: input/output error"))->toBeTrue();
});
