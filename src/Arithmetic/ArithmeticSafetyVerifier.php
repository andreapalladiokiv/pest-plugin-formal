<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Support\TemporaryDirectory;
use Pest\Formal\Verification\TheoremVerifier;
use RuntimeException;

/**
 * Writes generated range and divisor obligations into an isolated Lean
 * project and verifies every theorem independently. Missing evidence stays a
 * failed/unknown verification, never a counterexample or a source proof.
  * @api
  */
final class ArithmeticSafetyVerifier
{
    public function __construct(
        private readonly TheoremVerifier $verifier = new TheoremVerifier,
        private readonly ArithmeticSafetyObligationGenerator $generator = new ArithmeticSafetyObligationGenerator,
    ) {}

    public function verify(
        ArithmeticSafetySpecification $specification,
        ?float $timeoutSeconds = null,
        ?string $temporaryBaseDirectory = null,
        ?string $leanToolchain = null,
    ): ArithmeticSafetyReport {
        $generated = $this->generator->generate($specification);
        $results = [];

        foreach ($generated->obligations as $obligation) {
            $temporary = TemporaryDirectory::create($temporaryBaseDirectory, 'pest-formal-arithmetic-');

            try {
                $this->writeProject(
                    $temporary->path(),
                    $obligation->module,
                    $obligation->source,
                    $leanToolchain,
                );
                $project = new LeanProject(
                    directory: $temporary->path(),
                    module: $obligation->module,
                    timeoutSeconds: $timeoutSeconds ?? 120.0,
                );
                $verification = $this->verifier->verify(
                    project: $project,
                    declaration: $obligation->declaration,
                    expectedProposition: $obligation->proposition,
                    timeoutSeconds: $timeoutSeconds,
                );
                $results[] = new ArithmeticObligationResult($obligation, $verification);
            } finally {
                $temporary->remove();
            }
        }

        return new ArithmeticSafetyReport($specification, $generated, $results);
    }

    private function writeProject(string $directory, string $module, string $source, ?string $leanToolchain): void
    {
        $leanDirectory = $directory.DIRECTORY_SEPARATOR.'lean';

        if (! mkdir($leanDirectory, 0o777, true) && ! is_dir($leanDirectory)) {
            throw new RuntimeException("Unable to create generated Lean directory: {$leanDirectory}");
        }

        $toolchain = $leanToolchain ?? $this->defaultToolchain();
        $lakefile = <<<TOML
name = "pestformalarithmeticsafety"
version = "0.1.0"
defaultTargets = ["{$module}"]

[[lean_lib]]
name = "{$module}"
srcDir = "lean"
TOML;

        if (file_put_contents($directory.DIRECTORY_SEPARATOR.'lean-toolchain', $toolchain."\n") === false
            || file_put_contents($directory.DIRECTORY_SEPARATOR.'lakefile.toml', $lakefile."\n") === false
            || file_put_contents($leanDirectory.DIRECTORY_SEPARATOR.$module.'.lean', $source) === false) {
            throw new RuntimeException("Unable to write generated Lean project in {$directory}.");
        }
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
