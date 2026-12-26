<?php

declare(strict_types=1);

namespace Pest\Formal\Property;

use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Lean\DiagnosticClassifier;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Obligation\LeanObligationGenerator;
use Pest\Formal\Support\TemporaryDirectory;
use Pest\Formal\Verification\AssumptionSatisfiabilityChecker;
use Pest\Formal\Verification\AssumptionSatisfiabilityResult;
use Pest\Formal\Verification\AssumptionSatisfiabilityStatus;
use Pest\Formal\Verification\AxiomPolicy;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationResult;
use Pest\Formal\Verification\VerificationStatus;
use InvalidArgumentException;
use RuntimeException;

/**
 * Generates deterministic Lean obligations for a typed property and verifies
 * them with the existing Lean runner/verifier. A failed tactic is reported as
 * a proof failure, never as a counterexample. Contradictory assumptions require
 * a verified contradiction probe; if satisfiability cannot be established the
 * result says so instead of treating a failed or crashed probe as verified.
  * @api
  */
final class PropertyVerifier
{
    public function __construct(
        private readonly TheoremVerifier $verifier = new TheoremVerifier(),
        private readonly LeanObligationGenerator $generator = new LeanObligationGenerator(),
        private readonly DiagnosticClassifier $classifier = new DiagnosticClassifier(),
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

        if ($property->satisfyingAssignment !== null) {
            $suppliedError = (new SatisfyingAssignmentSearch())->validateSuppliedAssignment($property);

            if ($suppliedError !== null) {
                return new VerificationResult(
                    status: VerificationStatus::InvalidStatement,
                    module: LeanObligationGenerator::DEFAULT_MODULE,
                    declaration: '',
                    message: $suppliedError,
                );
            }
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
            $cacheDirectory,
            $cacheEnabled,
            $policy,
        );

        if ($result->status === VerificationStatus::ElaborationFailed
            && $this->classifier->isTacticFailure($result->diagnostics)) {
            $result = $this->copyResult(
                $result,
                status: VerificationStatus::ProofFailed,
                message: "Lean could not prove the generated obligation for \"{$property->name}\"; the tactic failed to close the goal and no refuting assignment was produced.",
            );
        }

        if (! $result->isVerified()) {
            return $result;
        }

        $satisfiability = (new AssumptionSatisfiabilityChecker($this->verifier, $this->generator, $this->classifier))->check(
            name: $property->name,
            bindings: $property->bindings,
            assumption: $property->assumption,
            timeoutSeconds: $timeoutSeconds,
            temporaryBaseDirectory: $temporaryBaseDirectory,
            leanToolchain: $leanToolchain,
            cacheDirectory: $cacheDirectory,
            cacheEnabled: $cacheEnabled,
            policy: $policy,
            satisfyingAssignment: $property->satisfyingAssignment,
        );

        return match ($satisfiability->status) {
            AssumptionSatisfiabilityStatus::Contradictory => $this->copyResult(
                $result,
                status: VerificationStatus::ContradictoryAssumptions,
                message: $satisfiability->message,
            ),
            AssumptionSatisfiabilityStatus::Satisfiable => $result,
            AssumptionSatisfiabilityStatus::Unknown => $this->unknownSatisfiabilityResult($result, $satisfiability),
            AssumptionSatisfiabilityStatus::Failure => $satisfiability->probe ?? $this->copyResult(
                $result,
                status: VerificationStatus::SatisfiabilityUnknown,
                message: $satisfiability->message,
            ),
        };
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
        ?string $cacheDirectory,
        bool $cacheEnabled,
        ?AxiomPolicy $policy,
    ): VerificationResult {
        $temporary = TemporaryDirectory::create($temporaryBaseDirectory, 'pest-formal-property-');

        try {
            $this->writeProject($temporary->path(), $module, $source, $leanToolchain);
            $project = new LeanProject(
                directory: $temporary->path(),
                module: $module,
                timeoutSeconds: $timeoutSeconds ?? 120.0,
            );

            return $this->verifier->verify(
                project: $project,
                declaration: $declaration,
                expectedProposition: $proposition,
                timeoutSeconds: $timeoutSeconds,
                cacheDirectory: $cacheDirectory,
                cacheEnabled: $cacheEnabled,
                policy: $policy,
            );
        } finally {
            $temporary->remove();
        }
    }

    private function unknownSatisfiabilityResult(
        VerificationResult $result,
        AssumptionSatisfiabilityResult $satisfiability,
    ): VerificationResult {
        $diagnostics = [...$result->diagnostics];

        if ($satisfiability->probe !== null) {
            foreach ($satisfiability->probe->diagnostics as $diagnostic) {
                $diagnostics[] = $diagnostic;
            }
        }

        return new VerificationResult(
            status: VerificationStatus::SatisfiabilityUnknown,
            module: $result->module,
            declaration: $result->declaration,
            expectedProposition: $result->expectedProposition,
            inspection: $result->inspection,
            diagnostics: $diagnostics,
            disallowedAxioms: $result->disallowedAxioms,
            message: $satisfiability->message,
            cacheKey: $result->cacheKey,
            cacheHit: $result->isCacheHit(),
        );
    }

    private function copyResult(
        VerificationResult $result,
        VerificationStatus $status,
        string $message,
    ): VerificationResult {
        return new VerificationResult(
            status: $status,
            module: $result->module,
            declaration: $result->declaration,
            expectedProposition: $result->expectedProposition,
            inspection: $result->inspection,
            diagnostics: $result->diagnostics,
            disallowedAxioms: $result->disallowedAxioms,
            message: $message,
            cacheKey: $result->cacheKey,
            cacheHit: $result->isCacheHit(),
        );
    }

    private function writeProject(string $directory, string $module, string $source, ?string $leanToolchain): void
    {
        $root = $directory;
        $leanDirectory = $root . DIRECTORY_SEPARATOR . 'lean';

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

        if (file_put_contents($root . DIRECTORY_SEPARATOR . 'lean-toolchain', $toolchain . "\n") === false
            || file_put_contents($root . DIRECTORY_SEPARATOR . 'lakefile.toml', $lakefile . "\n") === false
            || file_put_contents($leanDirectory . DIRECTORY_SEPARATOR . $module . '.lean', $source) === false) {
            throw new RuntimeException("Unable to write generated Lean project in {$root}.");
        }
    }

    private function defaultToolchain(): string
    {
        $packageRoot = dirname(__DIR__, 2);
        $path = $packageRoot . DIRECTORY_SEPARATOR . 'lean-toolchain';

        if (is_file($path)) {
            $contents = trim((string) file_get_contents($path));

            if ($contents !== '') {
                return $contents;
            }
        }

        return 'leanprover/lean4:v4.37.1';
    }
}
