<?php

declare(strict_types=1);

namespace Pest\Formal\Verification;

use InvalidArgumentException;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Lean\DiagnosticClassifier;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Lean\LeanRunner;
use Pest\Formal\Obligation\LeanObligationGenerator;
use Pest\Formal\Property\SatisfyingAssignmentSearch;
use Pest\Formal\Support\TemporaryDirectory;
use RuntimeException;

/**
 * Shared contradiction-probe and satisfiability handling for typed properties
 * and arithmetic-safety preconditions. A failed, killed or undecided probe
 * never establishes satisfiability: Lean tactic failure falls back to a
 * concrete assignment rechecked by DeclaredSemantics, while toolchain/process
 * failures, source-elaboration errors and undecided bounded search fail closed.
 *
 * @internal
 */
final readonly class AssumptionSatisfiabilityChecker
{
    public function __construct(
        private TheoremVerifier $verifier,
        private LeanObligationGenerator $generator,
        private DiagnosticClassifier $classifier = new DiagnosticClassifier,
        private SatisfyingAssignmentSearch $search = new SatisfyingAssignmentSearch,
    ) {}

    /**
     * @param  list<VariableBinding>  $bindings
     * @param  array<string, mixed>|null  $satisfyingAssignment
     */
    public function check(
        string $name,
        array $bindings,
        Expression $assumption,
        ?float $timeoutSeconds = null,
        ?string $temporaryBaseDirectory = null,
        ?string $leanToolchain = null,
        ?string $cacheDirectory = null,
        bool $cacheEnabled = true,
        ?AxiomPolicy $policy = null,
        ?array $satisfyingAssignment = null,
    ): AssumptionSatisfiabilityResult {
        $property = new PropertySpecification(
            $name,
            $bindings,
            $assumption,
            new BooleanLiteral(true),
            $satisfyingAssignment,
        );
        $suppliedError = $this->search->validateSuppliedAssignment($property);

        if ($suppliedError !== null) {
            return new AssumptionSatisfiabilityResult(
                status: AssumptionSatisfiabilityStatus::Failure,
                probe: new VerificationResult(
                    status: VerificationStatus::InvalidStatement,
                    module: LeanObligationGenerator::DEFAULT_MODULE,
                    declaration: '',
                    message: $suppliedError,
                ),
                message: $suppliedError,
            );
        }

        try {
            $probe = $this->generator->contradictionProbe($property);
        } catch (InvalidArgumentException $exception) {
            return new AssumptionSatisfiabilityResult(
                status: AssumptionSatisfiabilityStatus::Failure,
                probe: new VerificationResult(
                    status: VerificationStatus::InvalidStatement,
                    module: LeanObligationGenerator::DEFAULT_MODULE,
                    declaration: '',
                    message: $exception->getMessage(),
                ),
                message: $exception->getMessage(),
            );
        }

        $temporary = TemporaryDirectory::create($temporaryBaseDirectory, 'pest-formal-property-probe-');

        try {
            $this->writeProject($temporary->path(), $probe->module, $probe->source, $leanToolchain);
            $project = new LeanProject(
                directory: $temporary->path(),
                module: $probe->module,
                timeoutSeconds: $timeoutSeconds ?? 120.0,
            );
            $probeResult = $this->verifier->verify(
                project: $project,
                declaration: $probe->declaration,
                expectedProposition: $probe->proposition,
                timeoutSeconds: $timeoutSeconds,
                cacheDirectory: $cacheDirectory,
                cacheEnabled: $cacheEnabled,
                policy: $policy,
            );
        } finally {
            $temporary->remove();
        }

        if ($probeResult->isVerified()) {
            return new AssumptionSatisfiabilityResult(
                status: AssumptionSatisfiabilityStatus::Contradictory,
                probe: $probeResult,
                message: 'The assumptions are contradictory in the supported linear integer fragment, so the implication holds vacuously and does not specify reachable behavior.',
            );
        }

        $tacticFailure = $probeResult->status === VerificationStatus::ProofFailed
            || ($probeResult->status === VerificationStatus::ElaborationFailed
                && $this->classifier->isTacticFailure($probeResult->diagnostics));

        if (! $tacticFailure) {
            return new AssumptionSatisfiabilityResult(
                status: AssumptionSatisfiabilityStatus::Failure,
                probe: $probeResult,
                message: $probeResult->message ?? "Lean failed to run the contradiction probe for \"{$name}\" ({$probeResult->status->value}).",
            );
        }

        $assignment = $this->search->find($property);

        if ($assignment !== null) {
            return new AssumptionSatisfiabilityResult(
                status: AssumptionSatisfiabilityStatus::Satisfiable,
                probe: $probeResult,
                assignment: $assignment,
                message: 'A concrete satisfying assignment was rechecked by the declared semantics.',
            );
        }

        return new AssumptionSatisfiabilityResult(
            status: AssumptionSatisfiabilityStatus::Unknown,
            probe: $probeResult,
            message: "The Lean contradiction probe could not decide whether the assumptions for \"{$name}\" are satisfiable, and bounded concrete search did not establish a satisfying assignment; satisfiability is not established, so the property is not reported as verified. Next steps: supply a concrete satisfying assignment (typed properties support ->satisfiedBy([...])), simplify the assumptions so the contradiction probe can decide them, or use the opt-in Z3 adapter in Pest\\Formal\\Smt to propose a model; any supplied or solver-proposed assignment is still rechecked by DeclaredSemantics.",
        );
    }

    private function writeProject(string $directory, string $module, string $source, ?string $leanToolchain): void
    {
        $leanDirectory = $directory.DIRECTORY_SEPARATOR.'lean';

        if (! mkdir($leanDirectory, 0o777, true) && ! is_dir($leanDirectory)) {
            throw new RuntimeException("Unable to create generated Lean directory: {$leanDirectory}");
        }

        $toolchain = $leanToolchain ?? $this->defaultToolchain();
        $lakefile = <<<TOML
name = "pestformalpropertyprobe"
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
