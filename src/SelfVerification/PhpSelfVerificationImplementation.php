<?php

declare(strict_types=1);

namespace Pest\Formal\SelfVerification;

use InvalidArgumentException;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Lean\DeclarationInspection;
use Pest\Formal\Lean\DeclarationKind;
use Pest\Formal\Obligation\LeanObligationGenerator;
use Pest\Formal\Report\ContractEvidenceReporter;
use Pest\Formal\Semantics\DeclaredSemantics;
use Pest\Formal\Source\MethodSource;
use Pest\Formal\Contract\MethodContract;
use Pest\Formal\Verification\AxiomPolicy;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Verification\VerificationResult;
use Pest\Formal\Verification\VerificationStatus;

/**
 * Exercises the actual PHP obligation translator, declared-semantics replay,
 * axiom policy, contract evidence reporter and reporting policy. The behavior
 * compared with the Lean models is sampled PHP conformance, separate from the
 * universal Lean theorems.
  * @api
 */
final class PhpSelfVerificationImplementation implements SelfVerificationImplementation
{
    public function __construct(
        private readonly MethodContract $contract,
        private readonly PropertySpecification $property,
        private readonly LeanObligationGenerator $generator = new LeanObligationGenerator(),
        private readonly DeclaredSemantics $semantics = new DeclaredSemantics(),
        private readonly ContractEvidenceReporter $reporter = new ContractEvidenceReporter(),
    ) {}

    public function translate(SelfVerificationTranslationSample $sample): string
    {
        return $this->generator->generate($sample->property())->proposition;
    }

    public function evaluate(SelfVerificationTranslationSample $sample, SelfVerificationAssignment $assignment): array
    {
        $replay = $this->semantics->replay($sample->property(), $assignment->values);

        return [
            'assumption' => $replay->assumptionSatisfied,
            'conclusion' => $replay->conclusionSatisfied,
        ];
    }

    public function report(SelfVerificationReportingSample $sample): string
    {
        $request = $sample->request;
        $evidence = $sample->evidence;
        $declaration = $request['declaration'];
        $proposition = $request['proposition'];

        if ($evidence['status'] === 'timeout') {
            return $this->reportVerificationResult(
                new VerificationResult(
                    status: VerificationStatus::Timeout,
                    module: 'Formal.SelfVerification',
                    declaration: $declaration,
                    expectedProposition: $proposition,
                ),
                $declaration,
                $proposition,
                $evidence['axioms'],
            );
        }

        if ($evidence['status'] === 'search_only') {
            return match ($evidence['searchOutcome']) {
                'unknown' => VerificationOutcomeStatus::Unknown->value,
                'refuted' => VerificationOutcomeStatus::Refuted->value,
                'timeout' => VerificationOutcomeStatus::Timeout->value,
                'invalid_specification' => VerificationOutcomeStatus::InvalidSpecification->value,
                default => throw new InvalidArgumentException("Unsupported self-verification search outcome: {$evidence['searchOutcome']}"),
            };
        }

        if ($evidence['status'] === 'incomplete') {
            return $this->reportVerificationResult(
                new VerificationResult(
                    status: VerificationStatus::ProofFailed,
                    module: 'Formal.SelfVerification',
                    declaration: $declaration,
                    expectedProposition: $proposition,
                ),
                $declaration,
                $proposition,
                $evidence['axioms'],
            );
        }

        if ($evidence['declaration'] !== $declaration) {
            return $this->reportVerificationResult(
                new VerificationResult(
                    status: VerificationStatus::DeclarationNotFound,
                    module: 'Formal.SelfVerification',
                    declaration: $declaration,
                    expectedProposition: $proposition,
                ),
                $declaration,
                $proposition,
                $evidence['axioms'],
            );
        }

        if ($evidence['proposition'] !== $proposition) {
            return $this->reportVerificationResult(
                new VerificationResult(
                    status: VerificationStatus::StatementMismatch,
                    module: 'Formal.SelfVerification',
                    declaration: $declaration,
                    expectedProposition: $proposition,
                ),
                $declaration,
                $proposition,
                $evidence['axioms'],
            );
        }

        if ($evidence['propertyDeclaration'] !== $declaration) {
            return $this->reportVerificationResult(
                new VerificationResult(
                    status: VerificationStatus::DeclarationNotFound,
                    module: 'Formal.SelfVerification',
                    declaration: $declaration,
                    expectedProposition: $proposition,
                ),
                $declaration,
                $proposition,
                $evidence['axioms'],
            );
        }

        if ($evidence['propertyProposition'] !== $proposition) {
            return $this->reportVerificationResult(
                new VerificationResult(
                    status: VerificationStatus::StatementMismatch,
                    module: 'Formal.SelfVerification',
                    declaration: $declaration,
                    expectedProposition: $proposition,
                ),
                $declaration,
                $proposition,
                $evidence['axioms'],
            );
        }

        if (! $evidence['fresh']) {
            $source = $this->contract->source;
            $currentSource = new MethodSource(
                className: $source->className,
                methodName: $source->methodName,
                file: $source->file,
                fileHash: $source->fileHash,
                signature: $source->signature,
                signatureHash: $source->signatureHash,
                bodyHash: hash('sha256', $source->bodyHash . '|stale'),
                fingerprint: hash('sha256', $source->fingerprint . '|stale'),
                span: $source->span,
            );

            $evidenceResult = $this->reporter->propertyProof(
                $this->contract,
                $this->property,
                $this->verifiedResult($declaration, $proposition, $evidence['axioms']),
                currentSource: $currentSource,
            );

            return $evidenceResult->status->value;
        }

        $policy = new AxiomPolicy($request['allowedAxioms']);
        $disallowed = $policy->disallowed($evidence['axioms']);

        if ($disallowed !== []) {
            return $this->reportVerificationResult(
                new VerificationResult(
                    status: VerificationStatus::DisallowedAxiom,
                    module: 'Formal.SelfVerification',
                    declaration: $declaration,
                    expectedProposition: $proposition,
                    disallowedAxioms: $disallowed,
                ),
                $declaration,
                $proposition,
                $evidence['axioms'],
            );
        }

        return $this->reportVerificationResult(
            $this->verifiedResult($declaration, $proposition, $evidence['axioms']),
            $declaration,
            $proposition,
            $evidence['axioms'],
        );
    }

    /**
     * @param  list<string>  $axioms
     */
    private function verifiedResult(string $declaration, string $proposition, array $axioms): VerificationResult
    {
        return new VerificationResult(
            status: VerificationStatus::Verified,
            module: 'Formal.SelfVerification',
            declaration: $declaration,
            expectedProposition: $proposition,
            inspection: new DeclarationInspection(
                name: $declaration,
                kind: DeclarationKind::Theorem,
                proposition: $proposition,
                axioms: $axioms,
                statementMatches: true,
            ),
        );
    }

    /**
     * @param  list<string>  $axioms
     */
    private function reportVerificationResult(
        VerificationResult $result,
        string $declaration,
        string $proposition,
        array $axioms,
    ): string {
        $evidence = $this->reporter->propertyProof($this->contract, $this->property, $result);

        return $evidence->status->value;
    }
}
