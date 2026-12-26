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

    /**
     * Environment phrases are matched as standalone phrases, not as substrings
     * of identifiers or path components such as v0_killed, file_system or
     * /tmp/killed/project.
     */
    private const string ENVIRONMENT_FAILURE_PATTERN = '/(?<![A-Za-z0-9_\/-])(?:no space left on device|input\/output error|i\/o error|read-only file system|permission denied|cannot allocate memory|out of memory|too many open files|resource temporarily unavailable|disk quota exceeded|stale file handle|transport endpoint is not connected|unable to write|cannot write|failed to write|killed|segmentation fault|bus error|file system)(?![A-Za-z0-9_\/-])/i';

    private const string TOOLCHAIN_FAILURE_PATTERN = '/(?<![A-Za-z0-9_\/-])(?:no such toolchain|unknown toolchain|toolchain .* not installed|failed to find toolchain|not a valid toolchain)(?![A-Za-z0-9_\/-])/i';

    public function __construct(
        private readonly DiagnosticParser $parser = new DiagnosticParser(),
    ) {}

    /**
     * @param  list<Diagnostic>  $diagnostics
     */
    public function isTacticFailure(array $diagnostics): bool
    {
        $errors = array_values(array_filter(
            $diagnostics,
            static fn(Diagnostic $diagnostic): bool => $diagnostic->severity === DiagnosticSeverity::Error,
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
            static fn(Diagnostic $diagnostic): bool => $diagnostic->severity === DiagnosticSeverity::Error,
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

    /**
     * @param  list<string>  $additionalRoots
     */
    public function isEnvironmentFailure(
        string $output,
        ?string $projectDirectory = null,
        array $additionalRoots = [],
    ): bool {
        $evidence = $this->processOutputOutsideSourceDiagnostics($output, $projectDirectory, $additionalRoots);

        return preg_match(self::ENVIRONMENT_FAILURE_PATTERN, $evidence) === 1;
    }

    /**
     * @param  list<string>  $additionalRoots
     */
    public function isToolchainFailure(
        string $output,
        ?string $projectDirectory = null,
        array $additionalRoots = [],
    ): bool {
        $evidence = $this->processOutputOutsideSourceDiagnostics($output, $projectDirectory, $additionalRoots);

        return preg_match(self::TOOLCHAIN_FAILURE_PATTERN, $evidence) === 1;
    }

    public function isAbnormalExit(?int $exitCode): bool
    {
        return $exitCode === null || $exitCode < 0 || $exitCode >= 128;
    }

    /**
     * Removes Lean diagnostics that belong to the checked source together
     * with source paths, command traces and Lake progress noise before process
     * failure phrases are matched. When no project directory is supplied all
     * structured Lean diagnostics are treated as source diagnostics.
     *
     * @param  list<string>  $additionalRoots
     */
    private function processOutputOutsideSourceDiagnostics(
        string $output,
        ?string $projectDirectory,
        array $additionalRoots,
    ): string {
        $lines = preg_split('/\R/', $output);

        if ($lines === false) {
            $lines = [];
        }

        $roots = $projectDirectory === null
            ? []
            : $this->canonicalRoots([$projectDirectory, ...$additionalRoots]);
        $additionalRootPaths = $this->pathsWithin($additionalRoots);
        $paths = $this->sensitivePaths($projectDirectory, $additionalRoots);
        $evidence = [];
        $skippingDiagnostic = false;

        foreach ($lines as $line) {
            $parsed = $this->parser->parse($line);

            if ($parsed !== []) {
                $diagnostic = $parsed[0];
                $belongsToCheckedSource = $projectDirectory === null
                    || ($roots !== [] && $this->resolveDiagnosticSource($diagnostic->location->file, $roots) !== null)
                    || $this->pathIsWithinRoots($diagnostic->location->file, $additionalRootPaths);

                if ($belongsToCheckedSource) {
                    $skippingDiagnostic = true;

                    continue;
                }

                $skippingDiagnostic = false;
            }

            if ($skippingDiagnostic) {
                if (! $this->endsDiagnosticBlock($line)) {
                    continue;
                }

                $skippingDiagnostic = false;
            }

            if ($this->isIgnoredProcessLine($line)) {
                continue;
            }

            $sanitized = $line;

            foreach ($paths as $path) {
                $sanitized = str_replace($path, '<checked-source-path>', $sanitized);
            }

            $evidence[] = $sanitized;
        }

        return implode("\n", $evidence);
    }

    private function endsDiagnosticBlock(string $line): bool
    {
        $trimmed = trim($line);

        if ($trimmed === '') {
            return true;
        }

        if (str_starts_with(ltrim($line), 'trace:')) {
            return true;
        }

        if (preg_match('/^[✔✖⚠⏳]/u', $trimmed) === 1) {
            return true;
        }

        if (preg_match('/^(?:killed(?:\s+by\s+signal\b.*)?|segmentation fault(?:\s*\(.*\))?|bus error(?:\s*\(.*\))?|permission denied|no space left on device|input\/output error|i\/o error|read-only file system)$/i', $trimmed) === 1) {
            return true;
        }

        return preg_match('/^(?:info|warning|error):\s/i', $trimmed) === 1;
    }

    private function isIgnoredProcessLine(string $line): bool
    {
        $trimmed = trim($line);

        if ($trimmed === '') {
            return true;
        }

        if (str_starts_with(ltrim($line), 'trace:')) {
            return true;
        }

        if (preg_match('/^[✔✖⚠⏳]/u', $trimmed) === 1) {
            return true;
        }

        if (preg_match('/^info:\s+.*:\s+no previous manifest, creating one from scratch$/i', $trimmed) === 1) {
            return true;
        }

        if (preg_match('/^info:\s+toolchain not updated; already up-to-date$/i', $trimmed) === 1) {
            return true;
        }

        return preg_match('/^error:\s+build failed$/i', $trimmed) === 1;
    }

    /**
     * @param  list<string>  $additionalRoots
     * @return list<string>
     */
    private function sensitivePaths(?string $projectDirectory, array $additionalRoots): array
    {
        $paths = [];

        if ($projectDirectory !== null) {
            $paths[] = $projectDirectory;
            $paths[] = rtrim($projectDirectory, DIRECTORY_SEPARATOR);
            $real = realpath($projectDirectory);

            if ($real !== false) {
                $paths[] = $real;
                $paths[] = rtrim($real, DIRECTORY_SEPARATOR);
            }
        }

        foreach ($additionalRoots as $root) {
            $paths[] = $root;
            $paths[] = rtrim($root, DIRECTORY_SEPARATOR);
            $real = realpath($root);

            if ($real !== false) {
                $paths[] = $real;
                $paths[] = rtrim($real, DIRECTORY_SEPARATOR);
            }
        }

        $paths = array_values(array_filter(
            array_unique($paths),
            static fn(string $path): bool => $path !== '',
        ));
        usort($paths, static fn(string $left, string $right): int => strlen($right) <=> strlen($left));

        return $paths;
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function pathsWithin(array $paths): array
    {
        $roots = [];

        foreach ($paths as $path) {
            $trimmed = rtrim($path, DIRECTORY_SEPARATOR);

            if ($trimmed === '') {
                continue;
            }

            $roots[] = $trimmed;
            $real = realpath($trimmed);

            if ($real !== false) {
                $roots[] = rtrim($real, DIRECTORY_SEPARATOR);
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * Lexical containment check for generated source files that may already
     * have been removed before failure classification.
     *
     * @param  list<string>  $roots
     */
    private function pathIsWithinRoots(string $file, array $roots): bool
    {
        if (trim($file) === '' || ! str_starts_with($file, DIRECTORY_SEPARATOR)) {
            return false;
        }

        foreach ($roots as $root) {
            if (! str_starts_with($root, DIRECTORY_SEPARATOR)) {
                continue;
            }

            $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

            if ($file === $root || str_starts_with($file, $prefix)) {
                return true;
            }
        }

        return false;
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
                $candidates[] = $root . DIRECTORY_SEPARATOR . $file;
            }
        }

        foreach ($candidates as $candidate) {
            $real = realpath($candidate);

            if ($real === false || ! is_file($real) || ! str_ends_with(strtolower($real), '.lean')) {
                continue;
            }

            foreach ($roots as $root) {
                if ($real === $root || str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
                    return $real;
                }
            }
        }

        return null;
    }
}
