<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

use InvalidArgumentException;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Support\TemporaryDirectory;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationResult;
use RuntimeException;

/**
 * Writes generated stateful obligations into an isolated Lean project together
 * with the explicit model sources and verifies every theorem with real Lean
 * and the usual axiom policy. A failing mutation fails verification here; it
 * is never turned into a bounded-exploration result.
  * @api
  */
final class StatefulObligationVerifier
{
    public function __construct(
        private readonly StatefulObligationGenerator $generator = new StatefulObligationGenerator,
        private readonly TheoremVerifier $verifier = new TheoremVerifier,
        private readonly ?string $packageLeanDirectory = null,
    ) {}

    public function verify(
        StatefulSpecification $specification,
        StatefulLeanModel $model,
        ?float $timeoutSeconds = null,
        ?string $temporaryBaseDirectory = null,
        string $module = StatefulObligationGenerator::DEFAULT_MODULE,
        string $namespace = StatefulObligationGenerator::DEFAULT_NAMESPACE,
    ): StatefulProofReport {
        $generated = $this->generator->generate($specification, $model, $module, $namespace);
        $temporary = TemporaryDirectory::create($temporaryBaseDirectory, 'pest-formal-stateful-');

        try {
            $this->writeProject($temporary->path(), $generated, $model);
            $project = new LeanProject(
                directory: $temporary->path(),
                module: $generated->module,
                timeoutSeconds: $timeoutSeconds ?? 120.0,
            );
            $results = [];

            foreach ($generated->obligations as $obligation) {
                $results[$obligation->declaration] = $this->verifier->verify(
                    project: $project,
                    declaration: $obligation->declaration,
                    expectedProposition: $obligation->proposition,
                    timeoutSeconds: $timeoutSeconds,
                );
            }

            return new StatefulProofReport($generated, $results);
        } finally {
            $temporary->remove();
        }
    }

    private function writeProject(
        string $directory,
        GeneratedStatefulObligations $generated,
        StatefulLeanModel $model,
    ): void {
        $leanDirectory = $directory.DIRECTORY_SEPARATOR.'lean';
        $generatedRelative = str_replace('.', '/', $generated->module).'.lean';
        $generatedPath = $leanDirectory.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $generatedRelative);
        $normalizedGenerated = $this->normalizeRelativePath($generatedRelative);

        foreach ($model->sourceFiles as $sourceFile) {
            if ($this->normalizeRelativePath($sourceFile) === $normalizedGenerated) {
                throw new InvalidArgumentException("Lean model source file collides with generated obligations module: {$sourceFile}");
            }
        }

        if (! is_dir(dirname($generatedPath)) && ! mkdir(dirname($generatedPath), 0o777, true) && ! is_dir(dirname($generatedPath))) {
            throw new RuntimeException('Unable to create generated Lean directory: '.dirname($generatedPath));
        }

        $toolchain = $this->defaultToolchain();
        $lakefile = <<<TOML
name = "pestformalstateful"
version = "0.1.0"
defaultTargets = ["{$generated->module}"]

[[lean_lib]]
name = "Formal"
srcDir = "lean"
TOML;

        if (file_put_contents($directory.DIRECTORY_SEPARATOR.'lean-toolchain', $toolchain."\n") === false
            || file_put_contents($directory.DIRECTORY_SEPARATOR.'lakefile.toml', $lakefile."\n") === false) {
            throw new RuntimeException("Unable to write generated Lean project in {$directory}.");
        }

        $sourceRoot = $this->packageLeanDirectory ?? dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'lean';

        foreach ($model->sourceFiles as $sourceFile) {
            $source = rtrim($sourceRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$sourceFile;

            if (! is_file($source)) {
                throw new InvalidArgumentException("Lean model source file not found: {$sourceFile}");
            }

            $target = $leanDirectory.DIRECTORY_SEPARATOR.$sourceFile;

            if (! is_dir(dirname($target)) && ! mkdir(dirname($target), 0o777, true) && ! is_dir(dirname($target))) {
                throw new RuntimeException('Unable to create Lean source directory: '.dirname($target));
            }

            if (! copy($source, $target)) {
                throw new RuntimeException("Unable to copy Lean model source file: {$sourceFile}");
            }
        }

        if (file_put_contents($generatedPath, $generated->source) === false) {
            throw new RuntimeException("Unable to write generated obligations module in {$directory}.");
        }
    }

    private function normalizeRelativePath(string $path): string
    {
        $normalized = str_replace(['\\', DIRECTORY_SEPARATOR], '/', $path);
        $parts = [];

        foreach (explode('/', $normalized) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    private function defaultToolchain(): string
    {
        $path = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'lean-toolchain';

        if (is_file($path)) {
            $contents = trim((string) file_get_contents($path));

            if ($contents !== '') {
                return $contents;
            }
        }

        return 'leanprover/lean4:v4.37.1';
    }
}
