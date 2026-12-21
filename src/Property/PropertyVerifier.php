<?php

declare(strict_types=1);

namespace Pest\Formal\Property;

use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Obligation\LeanObligationGenerator;
use Pest\Formal\Support\TemporaryDirectory;
use Pest\Formal\Verification\AxiomPolicy;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationResult;
use Pest\Formal\Verification\VerificationStatus;
use InvalidArgumentException;
use RuntimeException;

/**
 * Generates deterministic Lean obligations for a typed property and verifies
 * them with the existing Lean runner/verifier. A failed tactic is reported as
 * a proof failure, never as a counterexample.
  * @api
  */
final class PropertyVerifier
{
    public function __construct(
        private readonly TheoremVerifier $verifier = new TheoremVerifier,
        private readonly LeanObligationGenerator $generator = new LeanObligationGenerator,
    ) {}

    public function verify(
        PropertySpecification $property,
        ?float $timeoutSeconds = null,
        ?string $temporaryBaseDirectory = null,
        ?string $leanToolchain = null,
        ?string $cacheDirectory = null,
        bool $cacheEnabled = true,
        ?AxiomPolicy $policy = null,
    ): VerificationResult {
        try {
            $obligation = $this->generator->generate($property);
        } catch (InvalidArgumentException $exception) {
            return new VerificationResult(
                status: VerificationStatus::InvalidStatement,
                module: LeanObligationGenerator::DEFAULT_MODULE,
                declaration: '',
                message: $exception->getMessage(),
            );
        }

        $result = $this->runObligation(
            $property,
            $obligation->module,
            $obligation->source,
            $obligation->declaration,
            $obligation->proposition,
            $timeoutSeconds,
            $temporaryBaseDirectory,
            $leanToolchain,
            replaceTacticFailureWithProofFailed: true,
            cacheDirectory: $cacheDirectory,
            cacheEnabled: $cacheEnabled,
            policy: $policy,
        );

        if (! $result->isVerified()) {
            return $result;
        }

        $probe = $this->generator->contradictionProbe($property);
        $probeResult = $this->runObligation(
            $property,
            $probe->module,
            $probe->source,
            $probe->declaration,
            $probe->proposition,
            $timeoutSeconds,
            $temporaryBaseDirectory,
            $leanToolchain,
            replaceTacticFailureWithProofFailed: false,
            cacheDirectory: $cacheDirectory,
            cacheEnabled: $cacheEnabled,
            policy: $policy,
        );

        if ($probeResult->isVerified()) {
            return new VerificationResult(
                status: VerificationStatus::ContradictoryAssumptions,
                module: $result->module,
                declaration: $result->declaration,
                expectedProposition: $result->expectedProposition,
                inspection: $result->inspection,
                diagnostics: $result->diagnostics,
                message: 'The assumptions are contradictory in the supported linear integer fragment, so the implication holds vacuously and does not specify reachable behavior.',
            );
        }

        if ($probeResult->status === VerificationStatus::ElaborationFailed) {
            return $result;
        }

        return $probeResult;
    }

    private function runObligation(
        PropertySpecification $property,
        string $module,
        string $source,
        string $declaration,
        string $proposition,
        ?float $timeoutSeconds,
        ?string $temporaryBaseDirectory,
        ?string $leanToolchain,
        bool $replaceTacticFailureWithProofFailed,
        ?string $cacheDirectory = null,
        bool $cacheEnabled = true,
        ?AxiomPolicy $policy = null,
    ): VerificationResult {
        $temporary = TemporaryDirectory::create($temporaryBaseDirectory, 'pest-formal-property-');

        try {
            $this->writeProject($temporary->path(), $module, $source, $leanToolchain);
            $project = new LeanProject(
                directory: $temporary->path(),
                module: $module,
                timeoutSeconds: $timeoutSeconds ?? 120.0,
            );

            $result = $this->verifier->verify(
                project: $project,
                declaration: $declaration,
                expectedProposition: $proposition,
                timeoutSeconds: $timeoutSeconds,
                cacheDirectory: $cacheDirectory,
                cacheEnabled: $cacheEnabled,
                policy: $policy,
            );

            if ($replaceTacticFailureWithProofFailed && $result->status === VerificationStatus::ElaborationFailed) {
                return new VerificationResult(
                    status: VerificationStatus::ProofFailed,
                    module: $module,
                    declaration: $declaration,
                    expectedProposition: $proposition,
                    inspection: $result->inspection,
                    diagnostics: $result->diagnostics,
                    disallowedAxioms: $result->disallowedAxioms,
                    message: "Lean could not prove the generated obligation for \"{$property->name}\"; the tactic failed to close the goal and no refuting assignment was produced.",
                );
            }

            return $result;
        } finally {
            $temporary->remove();
        }
    }

    private function writeProject(string $directory, string $module, string $source, ?string $leanToolchain): void
    {
        $root = $directory;
        $leanDirectory = $root.DIRECTORY_SEPARATOR.'lean';

        if (! mkdir($leanDirectory, 0o777, true) && ! is_dir($leanDirectory)) {
            throw new RuntimeException("Unable to create generated Lean directory: {$leanDirectory}");
        }

        $toolchain = $leanToolchain ?? $this->defaultToolchain();
        $lakefile = <<<TOML
name = "pestformalgenerated"
version = "0.1.0"
defaultTargets = ["{$module}"]

[[lean_lib]]
name = "{$module}"
srcDir = "lean"
TOML;

        if (file_put_contents($root.DIRECTORY_SEPARATOR.'lean-toolchain', $toolchain."\n") === false
            || file_put_contents($root.DIRECTORY_SEPARATOR.'lakefile.toml', $lakefile."\n") === false
            || file_put_contents($leanDirectory.DIRECTORY_SEPARATOR.$module.'.lean', $source) === false) {
            throw new RuntimeException("Unable to write generated Lean project in {$root}.");
        }
    }

    private function defaultToolchain(): string
    {
        $packageRoot = dirname(__DIR__, 2);
        $path = $packageRoot.DIRECTORY_SEPARATOR.'lean-toolchain';

        if (is_file($path)) {
            $contents = trim((string) file_get_contents($path));

            if ($contents !== '') {
                return $contents;
            }
        }

        return 'leanprover/lean4:v4.37.1';
    }
}
