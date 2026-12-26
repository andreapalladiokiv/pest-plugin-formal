<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

use InvalidArgumentException;
use Pest\Formal\Support\TemporaryDirectory;

/**
 * @api
 */
final class LeanRunner
{
    private const string MODULE_PATTERN = '/^[A-Za-z_][A-Za-z0-9_\']*(?:\.[A-Za-z_][A-Za-z0-9_\']*)*$/';

    private const string JSON_MARKER = 'PEST_FORMAL_JSON:';

    public function __construct(
        private readonly ProcessRunner $processes = new ProcessRunner(),
        private readonly DiagnosticParser $diagnostics = new DiagnosticParser(),
        private readonly DiagnosticClassifier $classifier = new DiagnosticClassifier(),
    ) {}

    public function run(
        LeanProject $project,
        string $declaration,
        ?string $expectedProposition = null,
        ?float $timeoutSeconds = null,
    ): LeanRunResult {
        $timeout = $timeoutSeconds ?? $project->timeoutSeconds;

        if ($timeout <= 0) {
            throw new InvalidArgumentException('Timeout must be greater than zero.');
        }

        if (preg_match(self::MODULE_PATTERN, $project->module) !== 1) {
            throw new InvalidArgumentException("Invalid Lean module name: {$project->module}");
        }

        if (preg_match(self::MODULE_PATTERN, $declaration) !== 1) {
            throw new InvalidArgumentException("Invalid Lean declaration name: {$declaration}");
        }

        if (! is_dir($project->directory)) {
            return $this->failure($project, $declaration, LeanRunStatus::ProcessFailure, "Lean project directory does not exist: {$project->directory}");
        }

        if (! is_file(rtrim($project->directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'lean-toolchain')) {
            return $this->failure($project, $declaration, LeanRunStatus::MissingToolchain, "Lean project has no lean-toolchain file: {$project->directory}");
        }

        $binaries = $this->resolveToolchainPaths($project);

        if ($binaries === null) {
            $lake = $this->processes->resolveExecutable($project->lakeBinary, $project->directory);

            if ($lake === null) {
                return $this->failure($project, $declaration, LeanRunStatus::MissingToolchain, "Lean toolchain executable not found: {$project->lakeBinary}");
            }

            return $this->failure($project, $declaration, LeanRunStatus::MissingToolchain, "Lean executable not found: {$project->leanBinary}");
        }

        $lake = $binaries['lake'];
        $lean = $binaries['lean'];

        return $this->withProjectLock($project->directory, fn(): LeanRunResult => $this->runToolchain($project, $declaration, $expectedProposition, $timeout, $lake, $lean));
    }

    /**
     * Resolves the Lean and Lake executables used for a project. The cache
     * fingerprint uses the same resolution as the runner.
     *
     * @return array{lean: string, lake: string}|null
     */
    public function resolveToolchainPaths(LeanProject $project): ?array
    {
        $lake = $this->processes->resolveExecutable($project->lakeBinary, $project->directory);
        $lean = $this->processes->resolveExecutable($project->leanBinary, $project->directory);

        if ($lake === null || $lean === null) {
            return null;
        }

        return ['lean' => $lean, 'lake' => $lake];
    }

    private function runToolchain(
        LeanProject $project,
        string $declaration,
        ?string $expectedProposition,
        float $timeout,
        string $lake,
        string $lean,
    ): LeanRunResult {
        $build = $this->processes->run(
            [$lake, 'build', $project->module],
            $project->directory,
            $timeout,
            $project->environment,
        );

        if ($build->timedOut) {
            return $this->fromProcessFailure($project, $declaration, LeanRunStatus::Timeout, $build, "Lean build timed out after {$timeout} seconds.");
        }

        if (! $build->started) {
            return $this->failure($project, $declaration, LeanRunStatus::MissingToolchain, $build->error ?? 'Unable to start Lean build.');
        }

        if (! $build->successful()) {
            $combined = $build->combinedOutput();
            $status = $this->elaborationOrProcessStatus($project->directory, $build, $combined);
            $message = $status === LeanRunStatus::ProcessFailure
                ? $this->processFailureMessage("Lean build process failed for module {$project->module}.", $build, $combined)
                : "Lean build failed for module {$project->module}.";

            return $this->fromProcessFailure($project, $declaration, $status, $build, $message);
        }

        $temporary = TemporaryDirectory::create($project->tempDirectory);
        $driver = $temporary->path() . DIRECTORY_SEPARATOR . 'Check.lean';

        try {
            $driverSource = "import {$project->module}\n" . (string) file_get_contents(__DIR__ . '/driver.lean');

            if (file_put_contents($driver, $driverSource) === false) {
                return $this->failure($project, $declaration, LeanRunStatus::ProcessFailure, "Unable to write Lean driver: {$driver}");
            }

            $environment = $project->environment;
            $environment['PEST_FORMAL_DECLARATION'] = $declaration;
            $environment['PEST_FORMAL_EXPECTED'] = false;
            $environment['PEST_FORMAL_EXPECTED_FILE'] = false;

            if ($expectedProposition !== null) {
                $expectedPath = $temporary->path() . DIRECTORY_SEPARATOR . 'Expected.txt';

                if (file_put_contents($expectedPath, $expectedProposition) === false) {
                    return $this->failure($project, $declaration, LeanRunStatus::ProcessFailure, "Unable to write expected proposition: {$expectedPath}");
                }

                $environment['PEST_FORMAL_EXPECTED_FILE'] = $expectedPath;
            }

            $inspect = $this->processes->run(
                [$lake, 'env', $lean, $driver],
                $project->directory,
                $timeout,
                $environment,
            );
        } finally {
            $temporary->remove();
        }

        if ($inspect->timedOut) {
            return $this->fromProcessFailure($project, $declaration, LeanRunStatus::Timeout, $inspect, "Lean declaration check timed out after {$timeout} seconds.");
        }

        if (! $inspect->started) {
            return $this->failure($project, $declaration, LeanRunStatus::MissingToolchain, $inspect->error ?? 'Unable to start Lean declaration check.');
        }

        $payload = $this->extractPayload($inspect->stdout);

        if (! $inspect->successful()) {
            $combined = $inspect->combinedOutput();
            $additionalRoots = [$temporary->path()];
            $status = $this->elaborationOrProcessStatus($project->directory, $inspect, $combined, $additionalRoots);
            $structuredPayload = is_array($payload) && in_array($payload['status'] ?? null, ['ok', 'missing'], true);
            $structuredDriverError = $structuredPayload
                && ! $this->classifier->isAbnormalExit($inspect->exitCode)
                && ! $this->classifier->isEnvironmentFailure($combined, $project->directory, $additionalRoots);

            if ($status === LeanRunStatus::MissingToolchain
                || (! $structuredDriverError
                    && ($status === LeanRunStatus::ProcessFailure || ! $structuredPayload))) {
                $message = $status === LeanRunStatus::ProcessFailure
                    ? $this->processFailureMessage("Lean declaration check process failed for {$declaration}.", $inspect, $combined)
                    : "Lean declaration check failed for {$declaration}.";

                return $this->fromProcessFailure($project, $declaration, $status, $inspect, $message);
            }
        }

        if ($payload === null) {
            return $this->fromProcessFailure(
                $project,
                $declaration,
                LeanRunStatus::ProcessFailure,
                $inspect,
                "Lean declaration check did not produce structured output for {$declaration}.",
            );
        }

        if (($payload['status'] ?? null) === 'missing') {
            return new LeanRunResult(
                status: LeanRunStatus::DeclarationNotFound,
                module: $project->module,
                declaration: $declaration,
                diagnostics: $this->diagnostics->parse($inspect->combinedOutput()),
                stdout: $inspect->stdout,
                stderr: $inspect->stderr,
                exitCode: $inspect->exitCode,
                message: "Declaration {$declaration} was not found in module {$project->module}.",
            );
        }

        if (($payload['status'] ?? null) !== 'ok') {
            return new LeanRunResult(
                status: LeanRunStatus::ProcessFailure,
                module: $project->module,
                declaration: $declaration,
                diagnostics: $this->diagnostics->parse($inspect->combinedOutput()),
                stdout: $inspect->stdout,
                stderr: $inspect->stderr,
                exitCode: $inspect->exitCode,
                message: "Unexpected Lean declaration payload for {$declaration}.",
            );
        }

        $matches = null;
        $expectedError = null;

        if ($expectedProposition !== null) {
            $expected = is_array($payload['expected'] ?? null) ? $payload['expected'] : [];
            $expectedStatus = $expected['status'] ?? 'invalid';

            if ($expectedStatus === 'matches') {
                $matches = true;
            } elseif ($expectedStatus === 'mismatch') {
                $matches = false;
            } else {
                $expectedError = is_string($expected['error'] ?? null)
                    ? $expected['error']
                    : 'The expected proposition could not be elaborated.';
            }
        }

        $axioms = [];

        foreach (is_array($payload['axioms'] ?? null) ? $payload['axioms'] : [] as $axiom) {
            if (is_string($axiom)) {
                $axioms[] = $axiom;
            }
        }

        $inspection = new DeclarationInspection(
            name: $declaration,
            kind: DeclarationKind::fromLean(is_string($payload['kind'] ?? null) ? $payload['kind'] : 'other'),
            proposition: is_string($payload['type'] ?? null) ? $payload['type'] : '',
            axioms: $axioms,
            statementMatches: $matches,
            expectedError: $expectedError,
        );

        return new LeanRunResult(
            status: LeanRunStatus::Success,
            module: $project->module,
            declaration: $declaration,
            diagnostics: $this->diagnostics->parse($inspect->combinedOutput()),
            stdout: $inspect->stdout,
            stderr: $inspect->stderr,
            exitCode: $inspect->exitCode,
            inspection: $inspection,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function extractPayload(string $stdout): ?array
    {
        $payload = null;

        $lines = preg_split('/\R/', $stdout);

        if ($lines === false) {
            $lines = [];
        }

        foreach ($lines as $line) {
            if (! str_starts_with($line, self::JSON_MARKER)) {
                continue;
            }

            $decoded = json_decode(substr($line, strlen(self::JSON_MARKER)), true);

            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        return $payload;
    }

    /**
     * Serializes Lake build/inspect operations that share a project directory.
     * Parallel Pest workers still have isolated temporary driver directories and
     * independent cache locks for different projects; this lock only protects
     * the project's shared .lake build tree from concurrent writers.
     *
     * @param callable(): LeanRunResult $callback
     */
    private function withProjectLock(string $directory, callable $callback): LeanRunResult
    {
        $real = realpath($directory);
        $identity = $real === false ? $directory : $real;
        $lockDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'pest-formal-locks';

        if (! is_dir($lockDirectory)) {
            @mkdir($lockDirectory, 0o777, true);
        }

        $lockPath = $lockDirectory . DIRECTORY_SEPARATOR . hash('sha256', $identity) . '.lock';
        $handle = @fopen($lockPath, 'ce');

        if ($handle === false) {
            return $callback();
        }

        if (! flock($handle, LOCK_EX)) {
            fclose($handle);

            return $callback();
        }

        try {
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @param  list<string>  $additionalRoots
     */
    private function elaborationOrProcessStatus(
        string $projectDirectory,
        ProcessOutcome $outcome,
        string $output,
        array $additionalRoots = [],
    ): LeanRunStatus {
        if ($this->classifier->isToolchainFailure($output, $projectDirectory, $additionalRoots)) {
            return LeanRunStatus::MissingToolchain;
        }

        if ($this->classifier->isAbnormalExit($outcome->exitCode)
            || $this->classifier->isEnvironmentFailure($output, $projectDirectory, $additionalRoots)) {
            return LeanRunStatus::ProcessFailure;
        }

        $diagnostics = $this->diagnostics->parse($output);

        return $this->classifier->diagnosticsBelongToCheckedSource($projectDirectory, $diagnostics)
            ? LeanRunStatus::ElaborationFailure
            : LeanRunStatus::ProcessFailure;
    }

    private function processFailureMessage(string $prefix, ProcessOutcome $outcome, string $output): string
    {
        $details = [];

        if ($outcome->exitCode !== null) {
            $details[] = "exit code {$outcome->exitCode}";
        }

        $lines = preg_split('/\R/', trim($output));

        if (is_array($lines) && isset($lines[0]) && trim($lines[0]) !== '') {
            $details[] = trim($lines[0]);
        }

        return $details === [] ? $prefix : $prefix . ' (' . implode('; ', $details) . ')';
    }

    private function failure(LeanProject $project, string $declaration, LeanRunStatus $status, string $message): LeanRunResult
    {
        return new LeanRunResult(
            status: $status,
            module: $project->module,
            declaration: $declaration,
            message: $message,
        );
    }

    private function fromProcessFailure(
        LeanProject $project,
        string $declaration,
        LeanRunStatus $status,
        ProcessOutcome $outcome,
        string $message,
    ): LeanRunResult {
        return new LeanRunResult(
            status: $status,
            module: $project->module,
            declaration: $declaration,
            diagnostics: $this->diagnostics->parse($outcome->combinedOutput()),
            stdout: $outcome->stdout,
            stderr: $outcome->stderr,
            exitCode: $outcome->exitCode,
            message: $outcome->error !== null ? "{$message} {$outcome->error}" : $message,
        );
    }
}
