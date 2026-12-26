<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Support\TemporaryDirectory;
use Pest\Formal\Verification\TheoremVerifier;
use RuntimeException;

/**
 * Generates a Lean project from an explicit value-object mapping and verifies
 * every structural extensionality theorem through real Lean.
  * @api
  */
final class ValueObjectLeanVerifier
{
    public function __construct(
        private readonly ValueObjectLeanGenerator $generator = new ValueObjectLeanGenerator(),
        private readonly TheoremVerifier $verifier = new TheoremVerifier(),
    ) {}

    public function verify(
        ValueObjectMapping $mapping,
        ?ValueObjectMappingRegistry $registry = null,
        ?float $timeoutSeconds = null,
        ?string $temporaryBaseDirectory = null,
        ?string $leanToolchain = null,
    ): ValueObjectModelReport {
        $generated = $this->generator->generate($mapping, $registry);
        $temporary = TemporaryDirectory::create($temporaryBaseDirectory, 'pest-formal-value-object-');

        try {
            $this->writeProject(
                $temporary->path(),
                $generated->module,
                $generated->source,
                $leanToolchain,
            );
            $project = new LeanProject(
                directory: $temporary->path(),
                module: $generated->module,
                timeoutSeconds: $timeoutSeconds ?? 120.0,
            );
            $results = [];

            foreach ($generated->declarations as $declaration) {
                $results[$declaration] = $this->verifier->verify(
                    project: $project,
                    declaration: $declaration,
                    timeoutSeconds: $timeoutSeconds,
                );
            }

            return new ValueObjectModelReport($mapping, $generated, $results);
        } finally {
            $temporary->remove();
        }
    }

    private function writeProject(string $directory, string $module, string $source, ?string $leanToolchain): void
    {
        $leanDirectory = $directory . DIRECTORY_SEPARATOR . 'lean';

        if (! mkdir($leanDirectory, 0o777, true) && ! is_dir($leanDirectory)) {
            throw new RuntimeException("Unable to create generated Lean directory: {$leanDirectory}");
        }

        $toolchain = $leanToolchain ?? $this->defaultToolchain();
        $lakefile = <<<TOML
name = "pestformalvalueobject"
version = "0.1.0"
defaultTargets = ["{$module}"]

[[lean_lib]]
name = "{$module}"
srcDir = "lean"
TOML;

        if (file_put_contents($directory . DIRECTORY_SEPARATOR . 'lean-toolchain', $toolchain . "\n") === false
            || file_put_contents($directory . DIRECTORY_SEPARATOR . 'lakefile.toml', $lakefile . "\n") === false
            || file_put_contents($leanDirectory . DIRECTORY_SEPARATOR . $module . '.lean', $source) === false) {
            throw new RuntimeException("Unable to write generated Lean project in {$directory}.");
        }
    }

    private function defaultToolchain(): string
    {
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'lean-toolchain';

        if (is_file($path)) {
            $contents = trim((string) file_get_contents($path));

            if ($contents !== '') {
                return $contents;
            }
        }

        return 'leanprover/lean4:v4.37.1';
    }
}
