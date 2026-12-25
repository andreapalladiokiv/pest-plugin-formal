<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

/**
 * Classifies parsed Lean diagnostics fail-closed. Source-elaboration errors
 * and tactic failures are kept separate from unrecognized process or
 * environment failures so neither is reported as a completed proof attempt.
 *
 * @internal
 */
final class DiagnosticClassifier
{
    private const string TACTIC_FAILURE_PATTERN = '/unsolved goals|omega (?:could not prove|failed)|linarith (?:failed|could not prove)|tactic\b[^\n]*(?:failed|could not prove|proved that)|no goals to be solved|failed to close (?:the )?goal|simp made no progress/i';

    private const string ENVIRONMENT_FAILURE_PATTERN = '/no space left on device|input\/output error|i\/o error|read-only file system|permission denied|cannot allocate memory|out of memory|too many open files|resource temporarily unavailable|disk quota exceeded|stale file handle|transport endpoint is not connected|unable to write|cannot write|failed to write|killed|segmentation fault|bus error|file system/i';

    /**
     * @param  list<Diagnostic>  $diagnostics
     */
    public function isTacticFailure(array $diagnostics): bool
    {
        $errors = array_values(array_filter(
            $diagnostics,
            static fn (Diagnostic $diagnostic): bool => $diagnostic->severity === DiagnosticSeverity::Error,
        ));

        if ($errors === []) {
            return false;
        }

        foreach ($errors as $diagnostic) {
            if (preg_match(self::TACTIC_FAILURE_PATTERN, $diagnostic->message) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * True only when there is at least one error diagnostic and every error
     * location resolves to an existing Lean source inside the checked project
     * (or one of the explicitly supplied additional roots).
     *
     * @param  list<Diagnostic>  $diagnostics
     * @param  list<string>  $additionalRoots
     */
    public function diagnosticsBelongToCheckedSource(
        string $projectDirectory,
        array $diagnostics,
        array $additionalRoots = [],
    ): bool {
        $errors = array_values(array_filter(
            $diagnostics,
            static fn (Diagnostic $diagnostic): bool => $diagnostic->severity === DiagnosticSeverity::Error,
        ));

        if ($errors === []) {
            return false;
        }

        $roots = $this->canonicalRoots([$projectDirectory, ...$additionalRoots]);

        if ($roots === []) {
            return false;
        }

        foreach ($errors as $diagnostic) {
            $file = $this->resolveDiagnosticSource($diagnostic->location->file, $roots);

            if ($file === null) {
                return false;
            }
        }

        return true;
    }

    public function isEnvironmentFailure(string $output): bool
    {
        return preg_match(self::ENVIRONMENT_FAILURE_PATTERN, $output) === 1;
    }

    public function isAbnormalExit(?int $exitCode): bool
    {
        return $exitCode === null || $exitCode < 0 || $exitCode >= 128;
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function canonicalRoots(array $paths): array
    {
        $roots = [];

        foreach ($paths as $path) {
            $real = realpath($path);

            if ($real !== false && is_dir($real)) {
                $roots[] = rtrim($real, DIRECTORY_SEPARATOR);
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * @param  list<string>  $roots
     */
    private function resolveDiagnosticSource(string $file, array $roots): ?string
    {
        if (trim($file) === '') {
            return null;
        }

        $candidates = [];

        if (str_starts_with($file, DIRECTORY_SEPARATOR)) {
            $candidates[] = $file;
        } else {
            foreach ($roots as $root) {
                $candidates[] = $root.DIRECTORY_SEPARATOR.$file;
            }
        }

        foreach ($candidates as $candidate) {
            $real = realpath($candidate);

            if ($real === false || ! is_file($real) || ! str_ends_with(strtolower($real), '.lean')) {
                continue;
            }

            foreach ($roots as $root) {
                if ($real === $root || str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
                    return $real;
                }
            }
        }

        return null;
    }
}
