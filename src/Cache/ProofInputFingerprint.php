<?php

declare(strict_types=1);

namespace Pest\Formal\Cache;

use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Lean\ProcessRunner;
use Pest\Formal\Verification\AxiomPolicy;

/**
 * Computes the content-addressed key for a Lean proof verification artifact.
 *
 * Components cover the requested declaration/proposition, resolved toolchain
 * files and binaries, relevant project configuration, the full transitive local
 * Lean import closure, explicit options/environment and the axiom policy. When
 * any input cannot be established unambiguously (missing source, unresolved
 * import, unreadable toolchain) the fingerprint is incomplete and callers must
 * disable cache reuse.
 *
 * @internal
 */
final readonly class ProofInputFingerprint
{
    public const int SCHEMA_VERSION = 1;

    /**
     * Imports supplied by the pinned Lean toolchain rather than this project.
     * Changes to them are captured by the toolchain fingerprint.
     */
    private const array TOOLCHAIN_IMPORT_PREFIXES = ['Init', 'Std', 'Lean', 'Lake'];

    /**
     * @param  array<string, mixed>  $components
     */
    private function __construct(
        public ?string $fingerprint,
        public array $components,
        public ?string $incompleteReason,
    ) {}

    public function isComplete(): bool
    {
        return $this->fingerprint !== null && $this->incompleteReason === null;
    }

    /**
     * @param  array{lean: string, lake: string}|null  $binaries
     */
    public static function compute(
        LeanProject $project,
        string $declaration,
        ?string $expectedProposition,
        ?float $timeoutSeconds,
        AxiomPolicy $policy,
        ?array $binaries = null,
        ?ProcessRunner $processes = null,
    ): self {
        $baseComponents = [
            'schemaVersion' => self::SCHEMA_VERSION,
            'kind' => 'lean-proof',
            'module' => $project->module,
            'declaration' => $declaration,
            'expectedProposition' => $expectedProposition,
            'options' => [
                'timeoutSeconds' => $timeoutSeconds === null ? null : sprintf('%.6F', $timeoutSeconds),
                'environment' => self::normalizeEnvironment($project->environment),
                'leanBinary' => $project->leanBinary,
                'lakeBinary' => $project->lakeBinary,
            ],
            'axiomPolicy' => [
                'allowedAxioms' => self::normalizedAxioms($policy->allowedAxioms),
                'sorryAxReserved' => true,
            ],
        ];

        $directory = realpath($project->directory);

        if ($directory === false || ! is_dir($directory)) {
            return self::incomplete($baseComponents, 'Lean project directory does not exist.');
        }

        $toolchainPath = $directory.DIRECTORY_SEPARATOR.'lean-toolchain';

        if (! is_file($toolchainPath) || ! is_readable($toolchainPath)) {
            return self::incomplete($baseComponents, 'Lean project has no readable lean-toolchain file.');
        }

        $toolchainContents = @file_get_contents($toolchainPath);

        if (! is_string($toolchainContents) || trim($toolchainContents) === '') {
            return self::incomplete($baseComponents, 'Lean toolchain file is empty or unreadable.');
        }

        $configuration = self::configurationFiles($directory);

        if (is_string($configuration)) {
            return self::incomplete($baseComponents, $configuration);
        }

        $resolvedBinaries = $binaries;

        if ($resolvedBinaries === null) {
            $processes ??= new ProcessRunner;
            $lean = $processes->resolveExecutable($project->leanBinary, $directory);
            $lake = $processes->resolveExecutable($project->lakeBinary, $directory);

            if ($lean === null || $lake === null) {
                return self::incomplete($baseComponents, 'Lean or Lake executable could not be resolved.');
            }

            $resolvedBinaries = ['lean' => $lean, 'lake' => $lake];
        }

        $leanFingerprint = self::binaryFingerprint($resolvedBinaries['lean']);
        $lakeFingerprint = self::binaryFingerprint($resolvedBinaries['lake']);

        if ($leanFingerprint === null || $lakeFingerprint === null) {
            return self::incomplete($baseComponents, 'Lean or Lake executable is missing or unreadable.');
        }

        $roots = self::sourceRoots($directory);
        $sources = [];
        $externalImports = [];
        $visited = [];
        $queue = [$project->module];
        $unresolved = null;

        while ($queue !== []) {
            $module = array_shift($queue);

            if (isset($visited[$module])) {
                continue;
            }

            $visited[$module] = true;
            $file = self::resolveModule($module, $roots);

            if ($file === null) {
                $unresolved ??= "Source file for module {$module} was not found in the Lean project.";

                break;
            }

            $contents = @file_get_contents($file);

            if (! is_string($contents)) {
                $unresolved ??= "Source file for module {$module} is unreadable: {$file}";

                break;
            }

            $hash = @hash('sha256', $contents);

            if (! is_string($hash)) {
                $unresolved ??= "Unable to hash source file for module {$module}: {$file}";

                break;
            }

            $sources[$module] = [
                'module' => $module,
                'path' => self::relativePath($file, $directory),
                'sha256' => $hash,
            ];

            $imports = self::imports($contents);
            sort($imports, SORT_STRING);

            foreach ($imports as $import) {
                if ($import === $module || isset($visited[$import])) {
                    continue;
                }

                $importFile = self::resolveModule($import, $roots);

                if ($importFile === null) {
                    if (self::isToolchainImport($import)) {
                        $externalImports[] = $import;

                        continue;
                    }

                    $unresolved ??= "Import {$import} from module {$module} could not be resolved to a Lean source file.";

                    break 2;
                }

                $queue[] = $import;
            }
        }

        if ($unresolved !== null) {
            return self::incomplete($baseComponents, $unresolved);
        }

        ksort($sources, SORT_STRING);
        sort($externalImports, SORT_STRING);
        $externalImports = array_values(array_unique($externalImports));

        $components = [
            ...$baseComponents,
            'toolchain' => [
                'leanToolchain' => trim($toolchainContents),
                'leanToolchainHash' => hash('sha256', $toolchainContents),
                'lean' => $leanFingerprint,
                'lake' => $lakeFingerprint,
            ],
            'configuration' => $configuration,
            'sources' => array_values($sources),
            'toolchainImports' => $externalImports,
        ];

        try {
            $encoded = json_encode($components, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException $exception) {
            return self::incomplete($baseComponents, 'Unable to encode cache key components: '.$exception->getMessage());
        }

        return new self(hash('sha256', $encoded), $components, null);
    }

    /**
     * @param  array<string, mixed>  $components
     */
    private static function incomplete(array $components, string $reason): self
    {
        return new self(null, $components, $reason);
    }

    /**
     * @return array<string, string>|string Returns a filename=>hash map or an incomplete reason.
     */
    private static function configurationFiles(string $directory): array|string
    {
        $candidates = ['lakefile.toml', 'lakefile.lean'];
        $hasLakefile = false;
        $hashes = [];

        foreach ($candidates as $candidate) {
            $path = $directory.DIRECTORY_SEPARATOR.$candidate;

            if (! is_file($path)) {
                continue;
            }

            if ($candidate === 'lakefile.toml' || $candidate === 'lakefile.lean') {
                $hasLakefile = true;
            }

            $contents = @file_get_contents($path);

            if (! is_string($contents)) {
                return "Configuration file is unreadable: {$candidate}";
            }

            $hashes[$candidate] = hash('sha256', $contents);
        }

        if (! $hasLakefile) {
            return 'Lean project has no accessible lakefile.toml or lakefile.lean.';
        }

        return $hashes;
    }

    /**
     * @return list<string>
     */
    private static function sourceRoots(string $directory): array
    {
        $roots = [];
        $lakefile = $directory.DIRECTORY_SEPARATOR.'lakefile.toml';

        if (is_file($lakefile)) {
            $contents = @file_get_contents($lakefile);

            if (is_string($contents) && preg_match_all('/srcDir\s*=\s*"([^"]*)"/', $contents, $matches) > 0) {
                foreach ($matches[1] as $srcDir) {
                    $roots[] = self::absolutePath($directory, $srcDir === '' ? '.' : $srcDir);
                }
            }
        }

        $roots[] = $directory.DIRECTORY_SEPARATOR.'lean';
        $roots[] = $directory;

        $packages = $directory.DIRECTORY_SEPARATOR.'.lake'.DIRECTORY_SEPARATOR.'packages';

        if (is_dir($packages)) {
            $entries = @scandir($packages) ?: [];

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $packageRoot = $packages.DIRECTORY_SEPARATOR.$entry;

                if (! is_dir($packageRoot)) {
                    continue;
                }

                $packageLakefile = $packageRoot.DIRECTORY_SEPARATOR.'lakefile.toml';

                if (is_file($packageLakefile)) {
                    $contents = @file_get_contents($packageLakefile);

                    if (is_string($contents) && preg_match_all('/srcDir\s*=\s*"([^"]*)"/', $contents, $matches) > 0) {
                        foreach ($matches[1] as $srcDir) {
                            $roots[] = self::absolutePath($packageRoot, $srcDir === '' ? '.' : $srcDir);
                        }

                        continue;
                    }
                }

                $roots[] = $packageRoot;
                $roots[] = $packageRoot.DIRECTORY_SEPARATOR.'lean';
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * @param  list<string>  $roots
     */
    private static function resolveModule(string $module, array $roots): ?string
    {
        $relative = str_replace('.', DIRECTORY_SEPARATOR, $module).'.lean';

        foreach ($roots as $root) {
            $candidate = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$relative;

            if (is_file($candidate) && is_readable($candidate)) {
                $real = realpath($candidate);

                return $real === false ? $candidate : $real;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function imports(string $contents): array
    {
        if (preg_match_all('/^\s*(?:public\s+|private\s+|meta\s+)?import\s+([A-Za-z_][A-Za-z0-9_\']*(?:\.[A-Za-z_][A-Za-z0-9_\']*)*)/m', $contents, $matches) < 1) {
            return [];
        }

        $imports = [];

        foreach ($matches[1] as $import) {
            $imports[] = $import;
        }

        return array_values(array_unique($imports));
    }

    private static function isToolchainImport(string $module): bool
    {
        $prefix = explode('.', $module, 2)[0];

        return in_array($prefix, self::TOOLCHAIN_IMPORT_PREFIXES, true);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function binaryFingerprint(string $path): ?array
    {
        $real = realpath($path);

        if ($real === false || ! is_file($real) || ! is_readable($real)) {
            return null;
        }

        $size = filesize($real);
        $mtime = filemtime($real);

        if ($size === false || $mtime === false) {
            return null;
        }

        $hash = null;

        if ($size <= 2_000_000) {
            $hashed = @hash_file('sha256', $real);
            $hash = is_string($hashed) ? $hashed : null;
        }

        return [
            'path' => $path,
            'realpath' => $real,
            'size' => $size,
            'mtime' => $mtime,
            'sha256' => $hash,
        ];
    }

    private static function relativePath(string $file, string $directory): string
    {
        $prefix = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        if (str_starts_with($file, $prefix)) {
            return substr($file, strlen($prefix));
        }

        return $file;
    }

    private static function absolutePath(string $directory, string $path): string
    {
        if (str_starts_with($path, DIRECTORY_SEPARATOR)) {
            return $path;
        }

        return rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$path;
    }

    /**
     * @param  array<string, string|false>  $environment
     * @return array<string, string|false>
     */
    private static function normalizeEnvironment(array $environment): array
    {
        ksort($environment, SORT_STRING);

        return $environment;
    }

    /**
     * @param  list<string>  $axioms
     * @return list<string>
     */
    private static function normalizedAxioms(array $axioms): array
    {
        $unique = array_values(array_unique($axioms));
        sort($unique, SORT_STRING);

        return $unique;
    }
}
