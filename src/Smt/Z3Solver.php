<?php

declare(strict_types=1);

namespace Pest\Formal\Smt;

use InvalidArgumentException;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Lean\ProcessRunner;
use Pest\Formal\Semantics\DeclaredSemantics;
use Pest\Formal\Support\TemporaryDirectory;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Optional, opt-in Z3 adapter for counterexample search.
 *
 * Z3 is never a Composer/runtime dependency. When the binary is absent or is
 * not the pinned version, search returns `unavailable` and Lean verification
 * remains completely usable. Solver UNSAT is reported as search evidence only
 * and never as a proof; SAT models are replayed independently against the
 * declared semantics before they are accepted as counterexamples.
 *
 * The solver binary is resolved only from the constructor `$binary` argument,
 * the `FORMAL_Z3_BINARY` environment variable, or `z3` on `PATH`, in that
 * order. There is no built-in machine-specific fallback path.
 */
final class Z3Solver
{
    public const string PINNED_VERSION = '4.13.4';

    /** @var array<string, string|null> */
    private array $versionCache = [];

    public function __construct(
        private readonly ?string $binary = null,
        private readonly float $timeoutSeconds = 5.0,
        private readonly ProcessRunner $processes = new ProcessRunner(),
        private readonly ?string $tempBaseDirectory = null,
        private readonly DeclaredSemantics $semantics = new DeclaredSemantics(),
    ) {
        if ($timeoutSeconds <= 0) {
            throw new InvalidArgumentException('Z3 timeout must be greater than zero.');
        }
    }

    public function resolveBinary(): ?string
    {
        $configured = $this->binary;

        if ($configured === null || $configured === '') {
            $environment = getenv('FORMAL_Z3_BINARY');

            if (is_string($environment) && $environment !== '') {
                $configured = $environment;
            }
        }

        if ($configured !== null && $configured !== '') {
            if (str_contains($configured, DIRECTORY_SEPARATOR)) {
                return $this->canonicalExecutable($configured);
            }

            return $this->canonicalExecutable((new ExecutableFinder())->find($configured));
        }

        return $this->canonicalExecutable((new ExecutableFinder())->find('z3'));
    }

    private function canonicalExecutable(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $resolved = realpath($path);

        if ($resolved === false || ! is_file($resolved) || ! is_executable($resolved)) {
            return null;
        }

        return $resolved;
    }

    public function version(): ?string
    {
        $binary = $this->resolveBinary();

        if ($binary === null) {
            return null;
        }

        if (array_key_exists($binary, $this->versionCache)) {
            return $this->versionCache[$binary];
        }

        $cwd = getcwd();
        $outcome = $this->processes->run([$binary, '--version'], $cwd === false ? '.' : $cwd, 10.0);

        if (! $outcome->successful()) {
            return $this->versionCache[$binary] = null;
        }

        $combined = trim($outcome->stdout . "\n" . $outcome->stderr);

        if (preg_match('/Z3 version\s+([^\s]+)/i', $combined, $matches) !== 1) {
            return $this->versionCache[$binary] = null;
        }

        return $this->versionCache[$binary] = $matches[1];
    }

    public function search(PropertySpecification $property, ?float $timeoutSeconds = null): SmtSearchResult
    {
        $timeout = $timeoutSeconds ?? $this->timeoutSeconds;

        if ($timeout <= 0) {
            throw new InvalidArgumentException('Z3 timeout must be greater than zero.');
        }

        try {
            $encoding = (new SmtLibEncoder())->encode($property);
        } catch (InvalidArgumentException $exception) {
            return new SmtSearchResult(
                status: SmtStatus::InvalidSpecification,
                message: $exception->getMessage(),
            );
        }

        $binary = $this->resolveBinary();

        if ($binary === null) {
            return new SmtSearchResult(
                status: SmtStatus::Unavailable,
                message: 'Z3 binary is not installed; the optional SMT backend is disabled and Lean proofs are unaffected. Install pinned Z3 ' . self::PINNED_VERSION . ' or set FORMAL_Z3_BINARY.',
            );
        }

        $version = $this->version();

        if ($version === null) {
            return new SmtSearchResult(
                status: SmtStatus::Unavailable,
                message: "Z3 binary could not report its version: {$binary}",
            );
        }

        if ($version !== self::PINNED_VERSION) {
            return new SmtSearchResult(
                status: SmtStatus::Unavailable,
                solverVersion: $version,
                message: 'Z3 version mismatch: required pinned ' . self::PINNED_VERSION . ", found {$version}.",
            );
        }

        $temporary = TemporaryDirectory::create($this->tempBaseDirectory, 'pest-formal-z3-');

        try {
            $checkFile = $temporary->path() . DIRECTORY_SEPARATOR . 'check.smt2';

            if (file_put_contents($checkFile, $this->checkScript($encoding, $timeout)) === false) {
                return new SmtSearchResult(SmtStatus::Unavailable, $version, message: 'Unable to write Z3 check script.');
            }

            $check = $this->processes->run(
                [$binary, $checkFile],
                $temporary->path(),
                max(0.1, $timeout + 0.5),
            );

            if (! $check->started) {
                return new SmtSearchResult(SmtStatus::Unavailable, $version, message: $check->error ?? 'Unable to start Z3.');
            }

            if ($check->timedOut) {
                return new SmtSearchResult(SmtStatus::Timeout, $version, message: "Z3 process timed out after {$timeout} seconds.", stdout: $check->stdout, stderr: $check->stderr);
            }

            $statuses = $this->extractStatuses($check->stdout);
            $reasons = $this->extractReasons($check->stdout);

            if (count($statuses) < 2) {
                $status = ($statuses[0] ?? null) === 'unknown' && $this->isTimeoutReason($reasons[0] ?? '', $timeout)
                    ? SmtStatus::Timeout
                    : SmtStatus::Unknown;

                return new SmtSearchResult(
                    status: $status,
                    solverVersion: $version,
                    message: 'Z3 did not return both assumption and violation statuses.',
                    stdout: $check->stdout,
                    stderr: $check->stderr,
                    exitCode: $check->exitCode,
                    assumptionStatus: $statuses[0] ?? null,
                    violationStatus: $statuses[1] ?? null,
                );
            }

            [$assumptionStatus, $violationStatus] = $statuses;

            if ($assumptionStatus === 'unsat') {
                return new SmtSearchResult(
                    status: SmtStatus::Contradictory,
                    solverVersion: $version,
                    message: 'The assumptions are unsatisfiable in Z3.',
                    stdout: $check->stdout,
                    stderr: $check->stderr,
                    exitCode: $check->exitCode,
                    assumptionStatus: $assumptionStatus,
                    violationStatus: $violationStatus,
                );
            }

            if ($assumptionStatus === 'unknown' && $this->isTimeoutReason($reasons[0] ?? '', $timeout)) {
                return new SmtSearchResult(SmtStatus::Timeout, $version, message: 'Z3 timed out while checking the assumptions.', stdout: $check->stdout, stderr: $check->stderr, exitCode: $check->exitCode, assumptionStatus: $assumptionStatus);
            }

            if ($assumptionStatus !== 'sat') {
                return new SmtSearchResult(SmtStatus::Unknown, $version, message: 'Z3 returned unknown for the assumptions.', stdout: $check->stdout, stderr: $check->stderr, exitCode: $check->exitCode, assumptionStatus: $assumptionStatus);
            }

            if ($violationStatus === 'unsat') {
                return new SmtSearchResult(
                    status: SmtStatus::Unsat,
                    solverVersion: $version,
                    message: 'Z3 found no violating assignment in the declared linear fragment; this is search evidence, not a Lean proof.',
                    stdout: $check->stdout,
                    stderr: $check->stderr,
                    exitCode: $check->exitCode,
                    assumptionStatus: $assumptionStatus,
                    violationStatus: $violationStatus,
                );
            }

            if ($violationStatus === 'unknown' && $this->isTimeoutReason($reasons[1] ?? '', $timeout)) {
                return new SmtSearchResult(SmtStatus::Timeout, $version, message: 'Z3 timed out while searching for a counterexample.', stdout: $check->stdout, stderr: $check->stderr, exitCode: $check->exitCode, assumptionStatus: $assumptionStatus, violationStatus: $violationStatus);
            }

            if ($violationStatus !== 'sat') {
                return new SmtSearchResult(SmtStatus::Unknown, $version, message: 'Z3 returned unknown for the violation query.', stdout: $check->stdout, stderr: $check->stderr, exitCode: $check->exitCode, assumptionStatus: $assumptionStatus, violationStatus: $violationStatus);
            }

            $modelFile = $temporary->path() . DIRECTORY_SEPARATOR . 'model.smt2';

            if (file_put_contents($modelFile, $this->modelScript($encoding, $timeout)) === false) {
                return new SmtSearchResult(SmtStatus::Unavailable, $version, message: 'Unable to write Z3 model script.');
            }

            $modelRun = $this->processes->run([$binary, $modelFile], $temporary->path(), max(0.1, $timeout + 0.5));

            if (! $modelRun->started) {
                return new SmtSearchResult(SmtStatus::Unavailable, $version, message: $modelRun->error ?? 'Unable to start Z3 for model extraction.');
            }

            if ($modelRun->timedOut) {
                return new SmtSearchResult(SmtStatus::Timeout, $version, message: 'Z3 timed out while extracting the model.', stdout: $modelRun->stdout, stderr: $modelRun->stderr);
            }

            $modelStatuses = $this->extractStatuses($modelRun->stdout);

            if (($modelStatuses[0] ?? null) !== 'sat') {
                return new SmtSearchResult(
                    status: SmtStatus::Unknown,
                    solverVersion: $version,
                    message: 'Z3 did not return a SAT model for the reported violation.',
                    stdout: $modelRun->stdout,
                    stderr: $modelRun->stderr,
                    exitCode: $modelRun->exitCode,
                    assumptionStatus: $assumptionStatus,
                    violationStatus: $violationStatus,
                );
            }

            try {
                $assignments = $encoding->symbols === []
                    ? []
                    : (new SmtValueParser())->parse($modelRun->stdout, $encoding->symbols, $encoding->types);
            } catch (InvalidArgumentException $exception) {
                return new SmtSearchResult(
                    status: SmtStatus::ModelFailure,
                    solverVersion: $version,
                    message: "Solver model could not be decoded: {$exception->getMessage()}",
                    stdout: $modelRun->stdout,
                    stderr: $modelRun->stderr,
                    exitCode: $modelRun->exitCode,
                    assumptionStatus: $assumptionStatus,
                    violationStatus: $violationStatus,
                );
            }

            $replay = $this->semantics->tryReplay($property, $assignments);

            if (! $replay->isModelViolation()) {
                return new SmtSearchResult(
                    status: SmtStatus::ModelFailure,
                    solverVersion: $version,
                    assignments: $assignments,
                    message: 'Solver candidate did not refute the declared semantics: ' . $replay->describe(),
                    modelReplay: $replay,
                    stdout: $modelRun->stdout,
                    stderr: $modelRun->stderr,
                    exitCode: $modelRun->exitCode,
                    assumptionStatus: $assumptionStatus,
                    violationStatus: $violationStatus,
                );
            }

            return new SmtSearchResult(
                status: SmtStatus::Sat,
                solverVersion: $version,
                assignments: $assignments,
                message: 'Z3 candidate replayed as a violation of the declared semantics.',
                modelReplay: $replay,
                stdout: $modelRun->stdout,
                stderr: $modelRun->stderr,
                exitCode: $modelRun->exitCode,
                assumptionStatus: $assumptionStatus,
                violationStatus: $violationStatus,
            );
        } finally {
            $temporary->remove();
        }
    }

    private function checkScript(SmtEncoding $encoding, float $timeout): string
    {
        return implode("\n", [
            '(set-option :timeout ' . max(1, (int) round($timeout * 1000)) . ')',
            '(set-option :produce-models true)',
            $encoding->declarations,
            "(assert {$encoding->assumption})",
            '(check-sat)',
            '(get-info :reason-unknown)',
            "(assert {$encoding->violation})",
            '(check-sat)',
            '(get-info :reason-unknown)',
            '',
        ]);
    }

    private function modelScript(SmtEncoding $encoding, float $timeout): string
    {
        $symbols = array_values($encoding->symbols);

        return implode("\n", [
            '(set-option :timeout ' . max(1, (int) round($timeout * 1000)) . ')',
            '(set-option :produce-models true)',
            $encoding->declarations,
            "(assert {$encoding->assumption})",
            "(assert {$encoding->violation})",
            '(check-sat)',
            $symbols === [] ? '' : '(get-value (' . implode(' ', $symbols) . '))',
            '',
        ]);
    }

    /**
     * @return list<string>
     */
    private function extractStatuses(string $stdout): array
    {
        $statuses = [];

        $lines = preg_split('/\R/', $stdout);

        if ($lines === false) {
            $lines = [];
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if (in_array($trimmed, ['sat', 'unsat', 'unknown'], true)) {
                $statuses[] = $trimmed;
            }
        }

        return $statuses;
    }

    /**
     * @return list<string>
     */
    private function extractReasons(string $stdout): array
    {
        $reasons = [];

        $lines = preg_split('/\R/', $stdout);

        if ($lines === false) {
            $lines = [];
        }

        foreach ($lines as $line) {
            if (preg_match('/^\(:reason-unknown\s+"(.*)"\)$/', trim($line), $matches) === 1) {
                $reasons[] = $matches[1];
            }
        }

        return $reasons;
    }

    private function isTimeoutReason(string $reason, float $timeout): bool
    {
        $normalized = strtolower($reason);

        if (str_contains($normalized, 'timeout') || str_contains($normalized, 'canceled') || str_contains($normalized, 'cancelled')) {
            return true;
        }

        // A configured millisecond deadline with an unknown result is a timeout
        // in the pinned solver's linear-integer fragment.
        return $reason === '' && $timeout > 0;
    }
}
