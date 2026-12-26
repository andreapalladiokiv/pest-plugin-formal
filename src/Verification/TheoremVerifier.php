<?php

declare(strict_types=1);

namespace Pest\Formal\Verification;

use Pest\Formal\Cache\ArtifactCache;
use Pest\Formal\Cache\ProofInputFingerprint;
use Pest\Formal\Cache\ProofVerificationCache;
use Pest\Formal\Lean\DeclarationKind;
use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Lean\LeanRunner;
use Pest\Formal\Lean\LeanRunStatus;

/**
 * @api
 */
final class TheoremVerifier
{
    public function __construct(
        private readonly LeanRunner $runner = new LeanRunner(),
        private readonly AxiomPolicy $defaultPolicy = new AxiomPolicy(),
        private readonly ?ProofVerificationCache $cache = null,
    ) {}

    public function verify(
        LeanProject $project,
        string $declaration,
        ?string $expectedProposition = null,
        ?AxiomPolicy $policy = null,
        ?float $timeoutSeconds = null,
        ?string $cacheDirectory = null,
        bool $cacheEnabled = true,
    ): VerificationResult {
        $policy ??= $this->defaultPolicy;

        $cache = null;

        if ($cacheEnabled) {
            $artifactCache = $cacheDirectory !== null
                ? new ArtifactCache($cacheDirectory)
                : null;

            if ($artifactCache !== null) {
                $cache = new ProofVerificationCache($artifactCache);
            } elseif ($this->cache !== null) {
                $cache = $this->cache;
            } else {
                $default = ArtifactCache::default();
                $cache = $default === null ? null : new ProofVerificationCache($default);
            }
        }

        if ($cache !== null) {
            $fingerprint = ProofInputFingerprint::compute(
                project: $project,
                declaration: $declaration,
                expectedProposition: $expectedProposition,
                timeoutSeconds: $timeoutSeconds ?? $project->timeoutSeconds,
                policy: $policy,
                binaries: $this->runner->resolveToolchainPaths($project),
            );

            if ($fingerprint->isComplete() && $fingerprint->fingerprint !== null) {
                $accept = static function (VerificationResult $result) use ($project, $declaration, $expectedProposition, $policy): bool {
                    if ($result->module !== $project->module
                        || $result->declaration !== $declaration
                        || $result->expectedProposition !== $expectedProposition) {
                        return false;
                    }

                    return $result->status !== VerificationStatus::Verified
                        || ($result->isVerified()
                            && $result->inspection !== null
                            && $policy->disallowed($result->inspection->axioms) === []);
                };

                $entry = $cache->remember(
                    $fingerprint->fingerprint,
                    fn(): VerificationResult => $this->verifyUncached($project, $declaration, $expectedProposition, $timeoutSeconds, $policy),
                    $accept,
                );

                return $entry['result'];
            }
        }

        return $this->verifyUncached($project, $declaration, $expectedProposition, $timeoutSeconds, $policy);
    }

    private function verifyUncached(
        LeanProject $project,
        string $declaration,
        ?string $expectedProposition,
        ?float $timeoutSeconds,
        AxiomPolicy $policy,
    ): VerificationResult {
        $run = $this->runner->run($project, $declaration, $expectedProposition, $timeoutSeconds);

        $status = match ($run->status) {
            LeanRunStatus::Success => null,
            LeanRunStatus::MissingToolchain => VerificationStatus::MissingToolchain,
            LeanRunStatus::Timeout => VerificationStatus::Timeout,
            LeanRunStatus::ElaborationFailure => VerificationStatus::ElaborationFailed,
            LeanRunStatus::DeclarationNotFound => VerificationStatus::DeclarationNotFound,
            LeanRunStatus::ProcessFailure => VerificationStatus::ProcessFailure,
        };

        if ($status !== null) {
            return new VerificationResult(
                status: $status,
                module: $project->module,
                declaration: $declaration,
                expectedProposition: $expectedProposition,
                diagnostics: $run->diagnostics,
                message: $run->message ?? "Lean run ended with status {$run->status->value}.",
            );
        }

        $inspection = $run->inspection;

        if ($inspection === null) {
            return new VerificationResult(
                status: VerificationStatus::ProcessFailure,
                module: $project->module,
                declaration: $declaration,
                expectedProposition: $expectedProposition,
                diagnostics: $run->diagnostics,
                message: 'Lean did not return declaration information.',
            );
        }

        if ($inspection->kind !== DeclarationKind::Theorem) {
            return new VerificationResult(
                status: VerificationStatus::NotATheorem,
                module: $project->module,
                declaration: $declaration,
                expectedProposition: $expectedProposition,
                inspection: $inspection,
                diagnostics: $run->diagnostics,
                message: "Declaration {$declaration} is a {$inspection->kind->value}, not a theorem.",
            );
        }

        if ($expectedProposition !== null && $inspection->expectedError !== null) {
            return new VerificationResult(
                status: VerificationStatus::InvalidStatement,
                module: $project->module,
                declaration: $declaration,
                expectedProposition: $expectedProposition,
                inspection: $inspection,
                diagnostics: $run->diagnostics,
                message: "Expected proposition could not be elaborated: {$inspection->expectedError}",
            );
        }

        if ($expectedProposition !== null && $inspection->statementMatches === false) {
            return new VerificationResult(
                status: VerificationStatus::StatementMismatch,
                module: $project->module,
                declaration: $declaration,
                expectedProposition: $expectedProposition,
                inspection: $inspection,
                diagnostics: $run->diagnostics,
                message: "Expected proposition \"{$expectedProposition}\" does not match theorem type \"{$inspection->proposition}\".",
            );
        }

        $disallowed = $policy->disallowed($inspection->axioms);

        if ($disallowed !== []) {
            $sorryNote = in_array('sorryAx', $disallowed, true)
                ? ' The proof depends on sorry, directly or transitively.'
                : '';

            return new VerificationResult(
                status: VerificationStatus::DisallowedAxiom,
                module: $project->module,
                declaration: $declaration,
                expectedProposition: $expectedProposition,
                inspection: $inspection,
                diagnostics: $run->diagnostics,
                disallowedAxioms: $disallowed,
                message: "Theorem {$declaration} uses disallowed axioms: " . implode(', ', $disallowed) . '.' . $sorryNote,
            );
        }

        return new VerificationResult(
            status: VerificationStatus::Verified,
            module: $project->module,
            declaration: $declaration,
            expectedProposition: $expectedProposition,
            inspection: $inspection,
            diagnostics: $run->diagnostics,
        );
    }
}
