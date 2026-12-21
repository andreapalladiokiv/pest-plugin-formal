<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use Closure;
use InvalidArgumentException;
use Pest\Formal\Contract\ContractClause;
use Pest\Formal\Contract\ContractResult;
use Pest\Formal\Arithmetic\ArithmeticSafetyReport;
use Pest\Formal\Arithmetic\ArithmeticSafetySpecification;
use Pest\Formal\Contract\MethodContract;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Obligation\LeanObligationGenerator;
use Pest\Formal\Expression\BigInteger;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BinaryOperator;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionFormatter;
use Pest\Formal\Expression\EnumCaseReference;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\MatchArm;
use Pest\Formal\Expression\MatchExpression;
use Pest\Formal\Expression\VariableReference;
use Pest\Formal\Obligation\GeneratedObligation;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Semantics\DeclaredSemantics;
use Pest\Formal\Source\MethodExtraction;
use Pest\Formal\Source\MethodSource;
use Pest\Formal\Source\SourceTranslationAssessment;
use Pest\Formal\Verification\VerificationOutcomeStatus;
use Pest\Formal\Verification\VerificationResult;
use Throwable;

/**
 * Reports contract evidence without conflating model proofs, unvalidated
 * translated obligations and sampled PHP checks. Every failure carries the
 * method, contract, PHP source location and assumptions.
  * @api
  */
final class ContractEvidenceReporter
{
    public function __construct(
        private readonly DeclaredSemantics $semantics = new DeclaredSemantics,
        private readonly LeanObligationGenerator $obligations = new LeanObligationGenerator,
        private readonly ?SourceTranslationAssessment $assessment = null,
    ) {}

    /**
     * @param  list<string>  $extraAssumptions
     */
    public function modelProof(
        MethodContract $contract,
        PropertySpecification $property,
        VerificationResult $result,
        array $extraAssumptions = [],
        ?MethodSource $currentSource = null,
    ): ContractEvidence {
        $assumptions = array_values(array_unique([
            ...$contract->assumptions(),
            ExpressionFormatter::format($property->assumption),
            ...$extraAssumptions,
        ]));
        $stale = $this->staleSourceEvidence(ContractEvidenceKind::ModelProof, $contract, $assumptions, $currentSource, false);

        if ($stale !== null) {
            return $stale;
        }

        $obligation = $this->obligations->generate($property);
        $correspondenceProblem = $this->modelProofCorrespondenceProblem($contract, $property);
        $status = VerificationOutcomeStatus::fromVerificationStatus($result->status);
        $matchesProperty = $result->declaration === $obligation->declaration
            && $result->expectedProposition === $obligation->proposition;
        $proven = $correspondenceProblem === null
            && $status === VerificationOutcomeStatus::Proven
            && $result->isVerified()
            && $matchesProperty;
        $effectiveStatus = $proven
            ? VerificationOutcomeStatus::Proven
            : (($correspondenceProblem !== null || $status === VerificationOutcomeStatus::Proven)
                ? VerificationOutcomeStatus::InvalidSpecification
                : $status);
        $summary = match (true) {
            $proven => "Lean verified model property \"{$property->name}\" under the declared assumptions.",
            $correspondenceProblem !== null => "Model proof for \"{$property->name}\" did not verify: property does not correspond to contract {$contract->target()}: {$correspondenceProblem}",
            $status === VerificationOutcomeStatus::Proven && ! $matchesProperty => "Model proof for \"{$property->name}\" did not verify: the verification result declaration or proposition does not match the generated property obligation.",
            default => "Model proof for \"{$property->name}\" did not verify: ".($result->message ?? $result->status->value),
        };

        return new ContractEvidence(
            kind: ContractEvidenceKind::ModelProof,
            status: $effectiveStatus,
            contract: $contract,
            assumptions: $assumptions,
            summary: $summary,
            failureLocation: $proven ? null : $contract->source->span,
            experimental: false,
            details: [
                'property' => $property->name,
                'declaration' => $result->declaration,
                'module' => $result->module,
                'verificationStatus' => $result->status->value,
                'verificationMessage' => $result->message,
                'correspondenceProblem' => $correspondenceProblem,
            ],
        );
    }

    /**
     * Reports verified range and valid-divisor obligations over an explicitly
     * supplied arithmetic expression. These remain model-only evidence even
     * when source extraction is unavailable, rejected or experimental, because
     * automatic PHP source translation is no-go in ADR 0001.
     *
     * @param  list<string>  $extraAssumptions
     */
    public function arithmeticSafety(
        MethodContract $contract,
        ArithmeticSafetySpecification $specification,
        ArithmeticSafetyReport $report,
        ?MethodExtraction $extraction = null,
        array $extraAssumptions = [],
    ): ContractEvidence {
        $extractionDetails = match (true) {
            $extraction === null => [
                'available' => false,
                'status' => 'unavailable',
                'modelOnly' => true,
            ],
            $extraction->isRejected() => [
                'available' => true,
                'status' => $extraction->status->value,
                'rejectionCode' => $extraction->rejection?->code,
                'modelOnly' => true,
            ],
            default => [
                'available' => true,
                'status' => $extraction->status->value,
                'experimental' => $extraction->isExperimental(),
                'modelOnly' => true,
            ],
        };
        $assumptions = array_values(array_unique([
            ...$contract->assumptions(),
            ...$extraAssumptions,
            'arithmetic safety precondition: '.$report->generated->precondition,
            'model-only arithmetic safety obligations; no PHP source translation claim (ADR 0001 no_go)',
        ]));
        $proven = $report->isVerified() && $report->results !== [];
        $status = $proven
            ? VerificationOutcomeStatus::Proven
            : VerificationOutcomeStatus::fromVerificationStatus($report->status());
        $summary = $proven
            ? "Model-only arithmetic safety obligations verified for \"{$specification->name}\" (range and valid-divisor obligations; source extraction unavailable does not affect model-only reporting, no PHP source translation claim)."
            : "Arithmetic safety obligations did not verify for \"{$specification->name}\": {$report->status()->value}.";

        return new ContractEvidence(
            kind: ContractEvidenceKind::ModelProof,
            status: $status,
            contract: $contract,
            assumptions: $assumptions,
            summary: $summary,
            failureLocation: $proven ? null : $contract->source->span,
            experimental: false,
            details: [
                'property' => $specification->name,
                'expression' => $report->generated->expression,
                'precondition' => $report->generated->precondition,
                'modelOnly' => true,
                'sourceExtraction' => $extractionDetails,
                'rangeObligations' => count($report->rangeResults()),
                'validDivisorObligations' => count($report->divisorResults()),
                'verificationStatus' => $report->status()->value,
                'obligations' => $report->toArray()['obligations'],
            ],
        );
    }

    /**
     * Runs concrete PHP samples against a method contract. Passing samples are
     * sampled evidence only, never a universal proof.
     *
     * @param  Closure(mixed...): mixed  $method
     * @param  list<array<string, mixed>>  $samples
     * @param  list<string>  $extraAssumptions
     */
    public function sampledPhpCheck(
        MethodContract $contract,
        Closure $method,
        array $samples,
        array $extraAssumptions = [],
        ?MethodSource $currentSource = null,
    ): ContractEvidence {
        $assumptions = $this->assumptions($contract, $extraAssumptions);
        $stale = $this->staleSourceEvidence(ContractEvidenceKind::SampledPhpCheck, $contract, $assumptions, $currentSource, false);

        if ($stale !== null) {
            return $stale;
        }

        if ($samples === []) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::SampledPhpCheck,
                status: VerificationOutcomeStatus::Unsupported,
                contract: $contract,
                assumptions: $assumptions,
                summary: 'No sample assignments were provided for the sampled PHP check.',
                failureLocation: $contract->source->span,
                details: [
                    'checkedSamples' => 0,
                    'passedSamples' => 0,
                    'failedSamples' => 0,
                    'skippedSamples' => 0,
                ],
            );
        }

        $checked = 0;
        $passed = 0;
        $failed = 0;
        $skipped = 0;
        $failure = null;

        foreach (array_values($samples) as $index => $sample) {
            if (! is_array($sample)) {
                throw new InvalidArgumentException("Sample at index {$index} must be an associative array of parameter assignments.");
            }

            $normalized = $this->normalizeSample($contract, $sample);

            if (! $this->clausesHold($contract->requires, $normalized)) {
                $skipped++;

                continue;
            }

            $checked++;
            $arguments = [];

            foreach ($contract->parameters as $parameter) {
                $arguments[] = $normalized[$parameter->name];
            }

            try {
                $observed = $method(...$arguments);
            } catch (Throwable $exception) {
                $failed++;
                $failure = [
                    'index' => $index,
                    'kind' => 'php_error',
                    'assignments' => $normalized,
                    'error' => $exception::class.': '.$exception->getMessage(),
                ];

                break;
            }

            $resultProblem = $this->resultTypeProblem($contract, $observed);

            if ($resultProblem !== null) {
                $failed++;
                $failure = [
                    'index' => $index,
                    'kind' => 'return_type',
                    'assignments' => $normalized,
                    'observed' => $this->printableValue($observed),
                    'problem' => $resultProblem,
                ];

                break;
            }

            $ensuresAssignments = [...$normalized, ContractResult::NAME => $observed];
            $failedClause = $this->firstFalseClause($contract->ensures, $ensuresAssignments);

            if ($failedClause !== null) {
                $failed++;
                $failure = [
                    'index' => $index,
                    'kind' => 'postcondition',
                    'assignments' => $normalized,
                    'result' => $this->printableValue($observed),
                    'clause' => $failedClause->format(),
                    'clauseLocation' => $failedClause->span->format(),
                ];

                break;
            }

            $passed++;
        }

        if ($failure !== null) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::SampledPhpCheck,
                status: VerificationOutcomeStatus::Refuted,
                contract: $contract,
                assumptions: $assumptions,
                summary: sprintf(
                    'Sampled PHP check refuted the contract for %s on sample index %d (%s): %s.',
                    $contract->target(),
                    $failure['index'],
                    $failure['kind'],
                    $this->failureSummary($failure),
                ),
                failureLocation: $contract->source->span,
                experimental: false,
                details: [
                    'checkedSamples' => $checked,
                    'passedSamples' => $passed,
                    'failedSamples' => $failed,
                    'skippedSamples' => $skipped,
                    'failure' => $failure,
                ],
            );
        }

        if ($checked === 0) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::SampledPhpCheck,
                status: VerificationOutcomeStatus::Unsupported,
                contract: $contract,
                assumptions: $assumptions,
                summary: 'No sample satisfied the contract preconditions; no sampled PHP evidence was produced.',
                failureLocation: $contract->source->span,
                experimental: false,
                details: [
                    'checkedSamples' => 0,
                    'passedSamples' => 0,
                    'failedSamples' => 0,
                    'skippedSamples' => $skipped,
                ],
            );
        }

        return new ContractEvidence(
            kind: ContractEvidenceKind::SampledPhpCheck,
            status: VerificationOutcomeStatus::Unknown,
            contract: $contract,
            assumptions: $assumptions,
            summary: sprintf(
                'Sampled PHP check passed %d/%d samples for %s; sampled checks are not a universal proof.',
                $passed,
                $checked,
                $contract->target(),
            ),
            experimental: false,
            details: [
                'checkedSamples' => $checked,
                'passedSamples' => $passed,
                'failedSamples' => 0,
                'skippedSamples' => $skipped,
                'sampledPassed' => true,
            ],
        );
    }

    /**
     * @param  list<string>  $extraAssumptions
     */
    public function translatedObligation(
        MethodContract $contract,
        MethodExtraction $extraction,
        ?VerificationResult $result = null,
        array $extraAssumptions = [],
        ?MethodSource $currentSource = null,
    ): ContractEvidence {
        $assessment = $this->assessment ?? SourceTranslationAssessment::current();
        $approved = $assessment->isApproved() && $extraction->translationApproved;
        $extra = $extraAssumptions;

        if (! $approved) {
            $extra[] = 'automatic PHP source translation is experimental/no_go (ADR 0001)';
        }

        $assumptions = $this->assumptions($contract, $extra);
        $stale = $this->staleSourceEvidence(ContractEvidenceKind::TranslatedObligation, $contract, $assumptions, $currentSource, ! $approved);

        if ($stale !== null) {
            return $stale;
        }

        if ($extraction->rejection !== null) {
            $rejection = $extraction->rejection;

            return new ContractEvidence(
                kind: ContractEvidenceKind::TranslatedObligation,
                status: VerificationOutcomeStatus::Unsupported,
                contract: $contract,
                assumptions: $assumptions,
                summary: "Translated obligation unavailable: source extraction rejected at {$rejection->span->format()}: {$rejection->reason}",
                failureLocation: $rejection->span,
                experimental: ! $approved,
                details: [
                    'translationDecision' => $assessment->decision->value,
                    'extractionStatus' => $extraction->status->value,
                    'rejectionCode' => $rejection->code,
                    'underlyingVerificationStatus' => $result?->status->value,
                ],
            );
        }

        if (! $approved) {
            $location = $extraction->expression?->span() ?? $contract->source->span;

            return new ContractEvidence(
                kind: ContractEvidenceKind::TranslatedObligation,
                status: VerificationOutcomeStatus::Unsupported,
                contract: $contract,
                assumptions: $assumptions,
                summary: 'Extracted expression is experimental prototype data only; automatic PHP source translation is no-go in ADR 0001 and cannot produce proof evidence.',
                failureLocation: $location,
                experimental: true,
                details: [
                    'translationDecision' => $assessment->decision->value,
                    'extractionStatus' => $extraction->status->value,
                    'underlyingVerificationStatus' => $result?->status->value,
                    'underlyingVerificationMessage' => $result?->message,
                ],
            );
        }

        if ($result === null) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::TranslatedObligation,
                status: VerificationOutcomeStatus::Unknown,
                contract: $contract,
                assumptions: $assumptions,
                summary: 'No verification result was supplied for the translated obligation.',
                failureLocation: $contract->source->span,
                experimental: true,
                details: ['translationDecision' => $assessment->decision->value],
            );
        }

        $expected = $this->expectedTranslatedObligation($contract, $extraction);
        $matchesObligation = $result->declaration === $expected->declaration
            && $result->expectedProposition === $expected->proposition;
        $status = VerificationOutcomeStatus::fromVerificationStatus($result->status);
        $proven = $status === VerificationOutcomeStatus::Proven
            && $result->isVerified()
            && $matchesObligation;
        $effectiveStatus = $proven
            ? VerificationOutcomeStatus::Proven
            : ($status === VerificationOutcomeStatus::Proven ? VerificationOutcomeStatus::InvalidSpecification : $status);
        $summary = match (true) {
            $proven => 'Translated obligation verified under the approved translation.',
            $status === VerificationOutcomeStatus::Proven && ! $matchesObligation => 'Translated obligation did not verify: the verification result declaration or proposition does not match the expected translated obligation.',
            default => 'Translated obligation did not verify: '.($result->message ?? $result->status->value),
        };

        return new ContractEvidence(
            kind: ContractEvidenceKind::TranslatedObligation,
            status: $effectiveStatus,
            contract: $contract,
            assumptions: $assumptions,
            summary: $summary,
            failureLocation: $proven ? null : $contract->source->span,
            experimental: false,
            details: [
                'translationDecision' => $assessment->decision->value,
                'underlyingVerificationStatus' => $result->status->value,
                'expectedDeclaration' => $expected->declaration,
                'expectedProposition' => $expected->proposition,
                'obligationMatches' => $matchesObligation,
            ],
        );
    }

    private function modelProofCorrespondenceProblem(MethodContract $contract, PropertySpecification $property): ?string
    {
        $contractParameters = [];

        foreach ($contract->parameters as $parameter) {
            $contractParameters[$parameter->name] = $parameter->type;
        }

        $bindings = [];

        foreach ($property->bindings as $binding) {
            $bindings[$binding->name] = $binding;
        }

        foreach ($property->bindings as $binding) {
            if ($binding->name === ContractResult::NAME) {
                if ($binding->type !== $contract->result->type) {
                    return "property result binding has type {$binding->type->value}, contract result has type {$contract->result->type->value}";
                }

                continue;
            }

            if (! isset($contractParameters[$binding->name])) {
                return "property binding \${$binding->name} is not a parameter of the contract";
            }

            if ($binding->type !== $contractParameters[$binding->name]) {
                return "property binding \${$binding->name} has type {$binding->type->value}, contract parameter has type {$contractParameters[$binding->name]->value}";
            }
        }

        foreach ($contract->parameters as $parameter) {
            if (! isset($bindings[$parameter->name])) {
                return "property is missing contract parameter \${$parameter->name}";
            }

            if ($bindings[$parameter->name]->type !== $parameter->type) {
                return "property binding \${$parameter->name} has type {$bindings[$parameter->name]->type->value}, contract parameter has type {$parameter->type->value}";
            }
        }

        $propertyConjuncts = $this->conjunctionCanonical($property->assumption);
        $requires = array_map(
            static fn (ContractClause $clause): string => $clause->canonical(),
            $contract->requires,
        );
        $ensures = array_map(
            static fn (ContractClause $clause): string => $clause->canonical(),
            $contract->ensures,
        );

        foreach ($requires as $clause) {
            if (! in_array($clause, $propertyConjuncts, true)) {
                return "property assumption does not include contract Requires clause {$clause}";
            }
        }

        foreach ($propertyConjuncts as $conjunct) {
            if ($conjunct === 'bool:true') {
                continue;
            }

            if (! in_array($conjunct, $requires, true) && ! in_array($conjunct, $ensures, true)) {
                return "property assumption clause {$conjunct} does not correspond to a contract Requires or Ensures clause";
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function conjunctionCanonical(Expression $expression): array
    {
        if ($expression instanceof BinaryExpression && $expression->operator === BinaryOperator::And) {
            return [...$this->conjunctionCanonical($expression->left), ...$this->conjunctionCanonical($expression->right)];
        }

        if ($expression instanceof BooleanLiteral && $expression->value) {
            return [];
        }

        return [\Pest\Formal\Expression\ExpressionCanonicalizer::canonical($expression)];
    }

    private function expectedTranslatedObligation(MethodContract $contract, MethodExtraction $extraction): GeneratedObligation
    {
        if ($extraction->expression === null) {
            throw new InvalidArgumentException('Translated obligation requires an extracted method expression.');
        }

        $requires = array_map(
            static fn (ContractClause $clause): Expression => $clause->expression,
            $contract->requires,
        );
        $ensures = array_map(
            fn (ContractClause $clause): Expression => $this->substituteResult($clause->expression, $extraction->expression),
            $contract->ensures,
        );
        $property = new PropertySpecification(
            name: 'translated '.$contract->target(),
            bindings: $extraction->bindings,
            assumption: $this->conjunction($requires),
            conclusion: $this->conjunction($ensures),
        );

        return $this->obligations->generate($property);
    }

    /**
     * @param  list<Expression>  $expressions
     */
    private function conjunction(array $expressions): Expression
    {
        if ($expressions === []) {
            return new BooleanLiteral(true);
        }

        $result = array_shift($expressions);

        foreach ($expressions as $expression) {
            $result = new BinaryExpression(BinaryOperator::And, $result, $expression);
        }

        return $result;
    }

    private function substituteResult(Expression $expression, Expression $replacement): Expression
    {
        if ($expression instanceof VariableReference) {
            return $expression->name === ContractResult::NAME ? $replacement : $expression;
        }

        if ($expression instanceof BinaryExpression) {
            return new BinaryExpression(
                operator: $expression->operator,
                left: $this->substituteResult($expression->left, $replacement),
                right: $this->substituteResult($expression->right, $replacement),
                span: $expression->span(),
            );
        }

        if ($expression instanceof MatchExpression) {
            return new MatchExpression(
                subject: $this->substituteResult($expression->subject, $replacement),
                arms: array_map(
                    fn (MatchArm $arm): MatchArm => new MatchArm(
                        cases: $arm->cases,
                        result: $this->substituteResult($arm->result, $replacement),
                        span: $arm->span,
                    ),
                    $expression->arms,
                ),
                span: $expression->span,
            );
        }

        if ($expression instanceof BooleanLiteral
            || $expression instanceof IntegerLiteral
            || $expression instanceof EnumCaseReference) {
            return $expression;
        }

        throw new InvalidArgumentException('Unsupported expression in translated obligation substitution: '.get_class($expression));
    }

    /**
     * @param  list<string>  $extraAssumptions
     * @return list<string>
     */
    private function assumptions(MethodContract $contract, array $extraAssumptions): array
    {
        return array_values(array_unique([...$contract->assumptions(), ...$extraAssumptions]));
    }

    /**
     * @param  list<string>  $assumptions
     */
    private function staleSourceEvidence(
        ContractEvidenceKind $kind,
        MethodContract $contract,
        array $assumptions,
        ?MethodSource $currentSource,
        bool $experimental,
    ): ?ContractEvidence {
        if ($currentSource === null) {
            return null;
        }

        $change = $currentSource->changesFrom($contract->source);

        if (! $change->hasChanged()) {
            return null;
        }

        return new ContractEvidence(
            kind: $kind,
            status: VerificationOutcomeStatus::Unsupported,
            contract: $contract,
            assumptions: $assumptions,
            summary: 'Method source changed since the contract was recorded ('.$change->describe().'); re-discover or revalidate the contract before using this evidence.',
            failureLocation: $currentSource->span,
            experimental: $experimental,
            details: [
                'sourceChange' => $change->describe(),
                'previousFingerprint' => $contract->source->fingerprint,
                'currentFingerprint' => $currentSource->fingerprint,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $sample
     * @return array<string, int|bool>
     */
    private function normalizeSample(MethodContract $contract, array $sample): array
    {
        $known = [];

        foreach ($contract->parameters as $parameter) {
            $known[$parameter->name] = true;

            if (! array_key_exists($parameter->name, $sample)) {
                throw new InvalidArgumentException("Sample is missing assignment for parameter \${$parameter->name}.");
            }

            $value = $sample[$parameter->name];

            if ($parameter->type === ExpressionType::Integer) {
                if (is_int($value)) {
                    continue;
                }

                if (is_string($value)) {
                    try {
                        BigInteger::fromDecimal($value)->toInt($parameter->name);
                    } catch (InvalidArgumentException $exception) {
                        throw new InvalidArgumentException("Sample parameter \${$parameter->name}: ".$exception->getMessage(), 0, $exception);
                    }

                    continue;
                }

                throw new InvalidArgumentException("Sample parameter \${$parameter->name} must be an integer or decimal string.");
            }

            if (! is_bool($value)) {
                throw new InvalidArgumentException("Sample parameter \${$parameter->name} must be a bool.");
            }
        }

        foreach (array_keys($sample) as $name) {
            if (! isset($known[$name])) {
                throw new InvalidArgumentException("Sample contains unknown parameter: {$name}");
            }
        }

        $normalized = [];

        foreach ($contract->parameters as $parameter) {
            $value = $sample[$parameter->name];

            if ($parameter->type === ExpressionType::Integer) {
                $normalized[$parameter->name] = is_string($value)
                    ? BigInteger::fromDecimal($value)->toInt($parameter->name)
                    : $value;
            } else {
                $normalized[$parameter->name] = $value;
            }
        }

        return $normalized;
    }

    /**
     * @param  list<ContractClause>  $clauses
     * @param  array<string, mixed>  $assignments
     */
    private function clausesHold(array $clauses, array $assignments): bool
    {
        foreach ($clauses as $clause) {
            $value = $this->semantics->evaluate($clause->expression, $assignments);

            if ($value !== true) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<ContractClause>  $clauses
     * @param  array<string, mixed>  $assignments
     */
    private function firstFalseClause(array $clauses, array $assignments): ?ContractClause
    {
        foreach ($clauses as $clause) {
            $value = $this->semantics->evaluate($clause->expression, $assignments);

            if ($value !== true) {
                return $clause;
            }
        }

        return null;
    }

    private function resultTypeProblem(MethodContract $contract, mixed $observed): ?string
    {
        if ($contract->result->type === ExpressionType::Integer && ! is_int($observed)) {
            return 'expected an int result, observed '.get_debug_type($observed);
        }

        if ($contract->result->type === ExpressionType::Boolean && ! is_bool($observed)) {
            return 'expected a bool result, observed '.get_debug_type($observed);
        }

        return null;
    }

    private function printableValue(mixed $value): string
    {
        if (is_int($value) || is_bool($value) || is_string($value)) {
            return var_export($value, true);
        }

        return get_debug_type($value);
    }

    /**
     * @param  array<string, mixed>  $failure
     */
    private function failureSummary(array $failure): string
    {
        return match ($failure['kind'] ?? null) {
            'php_error' => (string) ($failure['error'] ?? 'PHP error'),
            'return_type' => (string) ($failure['problem'] ?? 'invalid return type'),
            'postcondition' => sprintf(
                'postcondition %s failed for result %s with assignments %s',
                (string) ($failure['clause'] ?? ''),
                (string) ($failure['result'] ?? ''),
                json_encode($failure['assignments'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ),
            default => 'unknown sample failure',
        };
    }
}
