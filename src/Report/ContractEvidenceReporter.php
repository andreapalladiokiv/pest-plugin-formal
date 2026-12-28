<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use Closure;
use InvalidArgumentException;
use Pest\Formal\Contract\ContractClause;
use Pest\Formal\Contract\ContractFailureDescription;
use Pest\Formal\Contract\ContractInputDiscarded;
use Pest\Formal\Contract\ContractInputGenerator;
use Pest\Formal\Contract\ContractInvariants;
use Pest\Formal\Contract\ClassInvariant;
use Pest\Formal\Contract\ContractMemberResolver;
use Pest\Formal\Contract\ContractMethodCallFailed;
use Pest\Formal\Contract\ContractParameter;
use Pest\Formal\Contract\ContractReceiver;
use Pest\Formal\Contract\ContractSampleNormalizer;
use Pest\Formal\Contract\ContractValueObjects;
use Pest\Formal\Arithmetic\ArithmeticSafetyObligation;
use Pest\Formal\Arithmetic\ArithmeticSafetyObligationGenerator;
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
use Pest\Formal\Expression\FieldAccessExpression;
use Pest\Formal\Expression\EnumCaseReference;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\MatchArm;
use Pest\Formal\Expression\MatchExpression;
use Pest\Formal\Expression\MethodCallExpression;
use Pest\Formal\Expression\ResultExpression;
use Pest\Formal\Expression\ThisExpression;
use Pest\Formal\Expression\VariableReference;
use Pest\Formal\Obligation\GeneratedObligation;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Domain\DomainDefinitionException;
use Pest\Formal\Domain\EnumValue;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Domain\ValueObjectValue;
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
    public const int MINIMUM_CHECKED_SAMPLES = 8;

    private ?ContractInvariants $contractInvariants = null;

    public function __construct(
        private readonly DeclaredSemantics $semantics = new DeclaredSemantics(),
        private readonly LeanObligationGenerator $obligations = new LeanObligationGenerator(),
        private readonly ?SourceTranslationAssessment $assessment = null,
        private readonly ?ValueObjectMappingRegistry $mappings = null,
    ) {}

    private function contractInvariants(): ContractInvariants
    {
        return $this->contractInvariants ??= new ContractInvariants($this->mappings, $this->semantics);
    }

    /**
     * Reports model-only contract evidence. It never claims that a PHP method
     * body or return value was verified: a verified `Requires -> Ensures`
     * obligation is reported as `specification_consistent` (and remains a
     * non-successful method-contract verdict). Postconditions that name the
     * result by calling the contract method require an explicit result model,
     * which is unsupported in 1.0, so they fail closed as `unsupported` once
     * the property itself verifies.
     *
     * @param  list<string>  $extraAssumptions
     */
    public function modelProof(
        MethodContract $contract,
        PropertySpecification $property,
        VerificationResult $result,
        array $extraAssumptions = [],
        ?MethodSource $currentSource = null,
    ): ContractEvidence {
        return $this->modelPropertyEvidence(
            $contract,
            $property,
            $result,
            $extraAssumptions,
            $currentSource,
            propertyProofOnly: false,
        );
    }

    /**
     * Reports a verified typed property obligation attached to a contract.
     * This is property proof evidence only (used by self-verification's
     * reporting policy); it makes no claim about the PHP method body or return
     * value, is not method-contract evidence, and cannot make a
     * `ContractReport` successful.
     *
     * @internal
     * @param  list<string>  $extraAssumptions
     */
    public function propertyProof(
        MethodContract $contract,
        PropertySpecification $property,
        VerificationResult $result,
        array $extraAssumptions = [],
        ?MethodSource $currentSource = null,
    ): ContractEvidence {
        return $this->modelPropertyEvidence(
            $contract,
            $property,
            $result,
            $extraAssumptions,
            $currentSource,
            propertyProofOnly: true,
        );
    }

    /**
     * @param  list<string>  $extraAssumptions
     */
    private function modelPropertyEvidence(
        MethodContract $contract,
        PropertySpecification $property,
        VerificationResult $result,
        array $extraAssumptions,
        ?MethodSource $currentSource,
        bool $propertyProofOnly,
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

        $thisUses = $this->firstReceiverUse($contract);

        if ($thisUses !== null) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::ModelProof,
                status: VerificationOutcomeStatus::Unsupported,
                contract: $contract,
                assumptions: $assumptions,
                summary: sprintf(
                    'Model proof refused for %s: condition uses $this (the method receiver), which has no Lean model in 1.0. Receiver conditions are supported only by checkContract() and sampledPhpCheck() as sampled PHP evidence, not by modelProof().',
                    $contract->target(),
                ),
                failureLocation: $thisUses->span() ?? $contract->source->span,
                experimental: false,
                details: [
                    'property' => $property->name,
                    'claim' => $propertyProofOnly ? 'typed_property' : 'specification_consistency',
                    'methodVerified' => false,
                    'resultModel' => 'unsupported',
                    'reason' => 'unsupported_receiver_in_condition',
                    'translatable' => false,
                ],
            );
        }

        if ($this->contractUsesValueObjects($contract)) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::ModelProof,
                status: VerificationOutcomeStatus::Unsupported,
                contract: $contract,
                assumptions: $assumptions,
                summary: sprintf(
                    'Model proof refused for %s: mapped value-object conditions have no translation to Lean in 1.0. Value-object contracts are supported only by checkContract() and sampledPhpCheck() as sampled PHP evidence, not by modelProof().',
                    $contract->target(),
                ),
                failureLocation: $contract->source->span,
                experimental: false,
                details: [
                    'property' => $property->name,
                    'claim' => $propertyProofOnly ? 'typed_property' : 'specification_consistency',
                    'methodVerified' => false,
                    'resultModel' => 'unsupported',
                    'reason' => 'unsupported_value_object_in_condition',
                    'translatable' => false,
                ],
            );
        }

        $extraCalls = $this->extraMethodCalls($contract);

        if ($extraCalls !== []) {
            $firstCall = $extraCalls[0];

            return new ContractEvidence(
                kind: ContractEvidenceKind::ModelProof,
                status: VerificationOutcomeStatus::Unsupported,
                contract: $contract,
                assumptions: $assumptions,
                summary: sprintf(
                    'Model proof refused for %s: condition calls %s with other arguments, which has no translation to Lean. Extra method calls are supported only by checkContract() and sampledPhpCheck() as sampled PHP evidence, not by modelProof().',
                    $contract->target(),
                    $firstCall->formatDeclaration(),
                ),
                failureLocation: $firstCall->span() ?? $contract->source->span,
                experimental: false,
                details: [
                    'property' => $property->name,
                    'claim' => $propertyProofOnly ? 'typed_property' : 'specification_consistency',
                    'methodVerified' => false,
                    'resultModel' => 'unsupported',
                    'reason' => 'unsupported_method_call_in_condition',
                    'translatable' => false,
                    'extraMethodCalls' => array_map(
                        static fn(MethodCallExpression $call): string => $call->formatDeclaration(),
                        $extraCalls,
                    ),
                ],
            );
        }

        $obligation = $this->obligations->generate($property);
        $correspondenceProblem = $this->modelProofCorrespondenceProblem($contract, $property);
        $status = VerificationOutcomeStatus::fromVerificationStatus($result->status);
        $matchesProperty = $result->declaration === $obligation->declaration
            && $result->expectedProposition === $obligation->proposition;
        $leanVerified = $correspondenceProblem === null
            && $status === VerificationOutcomeStatus::Proven
            && $result->isVerified()
            && $matchesProperty;
        $resultConstrained = $this->contractPostconditionConstrainsResult($contract);
        $details = [
            'property' => $property->name,
            'declaration' => $result->declaration,
            'module' => $result->module,
            'verificationStatus' => $result->status->value,
            'verificationMessage' => $result->message,
            'correspondenceProblem' => $correspondenceProblem,
            'claim' => $propertyProofOnly ? 'typed_property' : 'specification_consistency',
            'methodVerified' => false,
            'resultConstrained' => $resultConstrained,
            'resultModel' => 'unsupported',
        ];

        if ($propertyProofOnly) {
            $proven = $leanVerified;
            $effectiveStatus = $proven
                ? VerificationOutcomeStatus::Proven
                : (($correspondenceProblem !== null || $status === VerificationOutcomeStatus::Proven)
                    ? VerificationOutcomeStatus::InvalidSpecification
                    : $status);
            $summary = match (true) {
                $proven => "Lean verified typed property \"{$property->name}\" under the declared assumptions (property proof only; not method-contract evidence and no claim about the PHP method body or return value).",
                $correspondenceProblem !== null => "Model proof for \"{$property->name}\" did not verify: property does not correspond to contract {$contract->target()}: {$correspondenceProblem}",
                $status === VerificationOutcomeStatus::Proven && ! $matchesProperty => "Model proof for \"{$property->name}\" did not verify: the verification result declaration or proposition does not match the generated property obligation.",
                default => "Model proof for \"{$property->name}\" did not verify: " . ($result->message ?? $result->status->value),
            };

            return new ContractEvidence(
                kind: ContractEvidenceKind::ModelProof,
                status: $effectiveStatus,
                contract: $contract,
                assumptions: $assumptions,
                summary: $summary,
                failureLocation: $proven ? null : $contract->source->span,
                experimental: false,
                details: $details,
            );
        }

        if ($correspondenceProblem !== null) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::ModelProof,
                status: VerificationOutcomeStatus::InvalidSpecification,
                contract: $contract,
                assumptions: $assumptions,
                summary: "Model-only contract evidence for \"{$property->name}\" did not establish specification consistency: property does not correspond to contract {$contract->target()}: {$correspondenceProblem}",
                failureLocation: $contract->source->span,
                experimental: false,
                details: $details,
            );
        }

        if (! $leanVerified) {
            $effectiveStatus = $status === VerificationOutcomeStatus::Proven
                ? VerificationOutcomeStatus::InvalidSpecification
                : $status;
            $summary = match (true) {
                $status === VerificationOutcomeStatus::Proven && ! $matchesProperty => "Model-only contract evidence for \"{$property->name}\" did not establish specification consistency: the verification result declaration or proposition does not match the generated property obligation.",
                default => "Model-only contract evidence for \"{$property->name}\" did not establish specification consistency: " . ($result->message ?? $result->status->value) . ' Model-only contract evidence makes no claim about the PHP method body or returned value; explicit result models are unsupported.',
            };

            return new ContractEvidence(
                kind: ContractEvidenceKind::ModelProof,
                status: $effectiveStatus,
                contract: $contract,
                assumptions: $assumptions,
                summary: $summary,
                failureLocation: $contract->source->span,
                experimental: false,
                details: $details,
            );
        }

        if ($resultConstrained) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::ModelProof,
                status: VerificationOutcomeStatus::Unsupported,
                contract: $contract,
                assumptions: $assumptions,
                summary: "Model-only contract evidence for \"{$property->name}\" cannot claim a postcondition that constrains the method result: explicit result models for a result call are unsupported in 1.0, so this is not evidence about the PHP method body or returned value.",
                failureLocation: $contract->source->span,
                experimental: false,
                details: $details,
            );
        }

        return new ContractEvidence(
            kind: ContractEvidenceKind::ModelProof,
            status: VerificationOutcomeStatus::SpecificationConsistent,
            contract: $contract,
            assumptions: $assumptions,
            summary: "Contract specification consistency only for \"{$property->name}\": Lean verified that contract Requires imply Ensures over the typed model for a postcondition that does not constrain the method result; this is NOT evidence about the PHP method body or returned value (no result model declared; method result models are unsupported in 1.0).",
            failureLocation: $contract->source->span,
            experimental: false,
            details: $details,
        );
    }

    private function contractPostconditionConstrainsResult(MethodContract $contract): bool
    {
        foreach ($contract->ensures as $clause) {
            if ($this->expressionReferencesResult($clause->expression)) {
                return true;
            }
        }

        return false;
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
            'arithmetic safety precondition: ' . $report->generated->precondition,
            'model-only arithmetic safety obligations; no PHP source translation claim (ADR 0001 no_go)',
        ]));
        $correspondenceProblem = $this->arithmeticSafetyCorrespondenceProblem($specification, $report);
        $proven = $correspondenceProblem === null && $report->isVerified() && $report->results !== [];
        $status = $correspondenceProblem !== null
            ? VerificationOutcomeStatus::InvalidSpecification
            : ($proven
                ? VerificationOutcomeStatus::Proven
                : VerificationOutcomeStatus::fromVerificationStatus($report->status()));
        $summary = match (true) {
            $proven => "Model-only arithmetic safety obligations verified for \"{$specification->name}\" (range and valid-divisor obligations; source extraction unavailable does not affect model-only reporting, no PHP source translation claim).",
            $correspondenceProblem !== null => "Arithmetic safety obligations for \"{$specification->name}\" did not verify: report does not correspond to the supplied specification: {$correspondenceProblem}",
            default => "Arithmetic safety obligations did not verify for \"{$specification->name}\": {$report->status()->value}.",
        };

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
                'expression' => $specification->expression->format(),
                'precondition' => ExpressionFormatter::format($specification->precondition),
                'modelOnly' => true,
                'sourceExtraction' => $extractionDetails,
                'rangeObligations' => count($report->rangeResults()),
                'validDivisorObligations' => count($report->divisorResults()),
                'verificationStatus' => $report->status()->value,
                'obligations' => $report->toArray()['obligations'],
                'correspondenceProblem' => $correspondenceProblem,
            ],
        );
    }

    /**
     * Runs concrete PHP samples against a method contract. Passing samples are
     * sampled evidence only, never a universal proof. Extra method calls in
     * Ensures are invoked through `$method`; call arguments that do not meet
     * Requires discard that input and are counted. An exception or a result of
     * the wrong type is a failure.
     *
     * @param  Closure(mixed...): mixed  $method
     * @param  array<array-key, mixed>  $samples
     * @param  list<string>  $extraAssumptions
     */
    public function sampledPhpCheck(
        MethodContract $contract,
        Closure $method,
        array $samples,
        array $extraAssumptions = [],
        ?MethodSource $currentSource = null,
        ?int $seed = null,
        ?int $inputCount = null,
        ?Closure $receiverMethod = null,
    ): ContractEvidence {
        $assumptions = $this->assumptions($contract, $extraAssumptions);
        $stale = $this->staleSourceEvidence(ContractEvidenceKind::SampledPhpCheck, $contract, $assumptions, $currentSource, false);

        if ($stale !== null) {
            return $stale;
        }

        if ($contract->isConstructor) {
            return $this->sampledConstructorCheck($contract, $method, $samples, $assumptions, $seed, $inputCount);
        }

        $receiver = ContractReceiver::forContract($contract, $this->mappings);
        $this->assertEnsuresReceiverFieldsReadonly($contract, $receiver);
        $notes = $this->constructorAttributeNotes($contract, $receiver);
        $receiverInvariants = ($receiver !== null && ! $receiver->isEnum)
            ? $this->contractInvariants()->treeHasInvariants($receiver->class)
            : false;
        $resultInvariants = false;
        $resultClass = null;

        if ($contract->result->type === ExpressionType::ValueObject && $contract->result->valueObjectClass !== null) {
            $resultClass = $contract->result->valueObjectClass;
            $resultInvariants = $this->contractInvariants()->treeHasInvariants($resultClass);
        }

        $samples = array_values($samples);
        $totalInputs = $inputCount ?? count($samples);

        if ($samples === []) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::SampledPhpCheck,
                status: VerificationOutcomeStatus::Unsupported,
                contract: $contract,
                assumptions: $assumptions,
                summary: sprintf(
                    'Too few inputs satisfied the contract preconditions for %s: checked=0 inputs=%d%s; no sample assignments meeting Requires were available for the sampled PHP check. Add inputs or relax Requires. This is a test with sampled evidence, not a proof.',
                    $contract->target(),
                    $totalInputs,
                    $seed !== null ? ' seed=' . $seed : '',
                ),
                failureLocation: $contract->source->span,
                details: [
                    'checkedSamples' => 0,
                    'passedSamples' => 0,
                    'failedSamples' => 0,
                    'skippedSamples' => 0,
                    'discardedSamples' => 0,
                    'inputCount' => $totalInputs,
                    ...($seed !== null ? ['seed' => $seed] : []),
                ],
            );
        }

        $checked = 0;
        $passed = 0;
        $failed = 0;
        $skipped = 0;
        $discarded = 0;
        $constructionDiscarded = 0;
        $discardedEntries = [];
        $attemptedKeys = [];
        $failure = null;
        $exhaustiveDomainSize = (new ContractInputGenerator(mappings: $this->mappings))->finiteDomainSize($contract);

        foreach ($samples as $index => $sample) {
            if (! is_array($sample)) {
                throw new InvalidArgumentException("Sample at index {$index} must be an associative array of parameter assignments.");
            }

            $normalized = ContractSampleNormalizer::normalize($contract, $sample, $this->mappings);
            $receiverModel = $receiver !== null ? ($normalized[$receiver->sampleKey()] ?? null) : null;
            $receiverPrintable = $receiver !== null && $receiverModel !== null
                ? $receiver->printable($receiverModel)
                : null;
            $printableAssignments = $this->printableAssignments($normalized, $receiver);

            if (! $this->clausesHold($contract->requires, $normalized)) {
                $skipped++;

                continue;
            }

            $attemptedKeys[json_encode($printableAssignments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)] = true;
            $arguments = [];

            foreach ($contract->parameters as $parameter) {
                $arguments[] = $normalized[$parameter->name];
            }

            $runtimeReceiver = null;

            if ($receiver !== null) {
                try {
                    $runtimeReceiver = $this->runtimeReceiver($receiver, $receiverModel);
                } catch (Throwable $exception) {
                    if (! $exception instanceof \Exception) {
                        $error = $exception::class . ': ' . $exception->getMessage();
                        $checked++;
                        $failed++;
                        $failure = [
                            'index' => $index,
                            'kind' => 'php_error',
                            'assignments' => $printableAssignments,
                            ...($receiverPrintable !== null ? ['receiver' => $receiverPrintable] : []),
                            'error' => $error,
                            'problem' => 'constructor/factory for $this failed with PHP error: ' . $error,
                            'calls' => [[
                                'kind' => 'construction',
                                'call' => '$this',
                                'arguments' => [],
                                'error' => $error,
                            ]],
                        ];

                        break;
                    }

                    $discarded++;
                    $constructionDiscarded++;
                    $discardedEntries[] = [
                        'index' => $index,
                        'kind' => 'construction',
                        'assignments' => $printableAssignments,
                        'call' => '$this',
                        'error' => $exception::class . ': ' . $exception->getMessage(),
                    ];

                    continue;
                }
            }


            if ($receiverInvariants) {
                try {
                    $builtReceiverModel = $this->contractInvariants()->modelForObject($runtimeReceiver, $receiver->class);
                } catch (Throwable $exception) {
                    $error = $exception::class . ': ' . $exception->getMessage();
                    $checked++;
                    $failed++;
                    $failure = [
                        'index' => $index,
                        'kind' => 'invariant',
                        'phase' => 'receiver_before_call',
                        'assignments' => $printableAssignments,
                        ...($receiverPrintable !== null ? ['receiver' => $receiverPrintable] : []),
                        'problem' => 'could not read receiver fields for invariant check: ' . $error,
                        'error' => $error,
                        'calls' => [],
                    ];

                    break;
                }

                $violation = $this->contractInvariants()->firstViolation($builtReceiverModel, 'receiver');

                if ($violation !== null) {
                    $checked++;
                    $failed++;
                    $invariant = $violation['invariant'];
                    $failure = [
                        'index' => $index,
                        'kind' => 'invariant',
                        'phase' => 'receiver_before_call',
                        'assignments' => $printableAssignments,
                        ...($receiverPrintable !== null ? ['receiver' => $receiverPrintable] : []),
                        'clause' => $invariant->format(),
                        'clauseLocation' => $invariant->span->format(),
                        'problem' => $violation['problem'] ?? 'receiver violates invariant ' . $invariant->format() . ' on ' . $violation['path'],
                        'calls' => [],
                    ];

                    break;
                }
            }

            $failedConstructionCall = $contract->source->methodName;

            try {
                $runtimeArguments = [];

                foreach ($contract->parameters as $parameter) {
                    $failedConstructionCall = '$' . $parameter->name;
                    $runtimeArguments[] = $this->runtimeArgument($parameter, $normalized[$parameter->name]);
                }
            } catch (Throwable $exception) {
                if (! $exception instanceof \Exception) {
                    $error = $exception::class . ': ' . $exception->getMessage();
                    $checked++;
                    $failed++;
                    $failure = [
                        'index' => $index,
                        'kind' => 'php_error',
                        'assignments' => $printableAssignments,
                        ...($receiverPrintable !== null ? ['receiver' => $receiverPrintable] : []),
                        'error' => $error,
                        'problem' => 'constructor/factory for ' . $failedConstructionCall . ' failed with PHP error: ' . $error,
                        'calls' => [[
                            'kind' => 'construction',
                            'call' => $failedConstructionCall,
                            'arguments' => [],
                            'error' => $error,
                        ]],
                    ];

                    break;
                }

                $discarded++;
                $constructionDiscarded++;
                $discardedEntries[] = [
                    'index' => $index,
                    'kind' => 'construction',
                    'assignments' => $printableAssignments,
                    'call' => $contract->source->methodName,
                    'error' => $exception::class . ': ' . $exception->getMessage(),
                ];

                continue;
            }

            $canonicalCall = (new ResultExpression(
                $contract->source->methodName,
                array_map(static fn($parameter): string => $parameter->name, $contract->parameters),
                $contract->result->type,
                $contract->result->enumClass,
                null,
                $contract->result->valueObjectClass,
                $contract->methodIsStatic,
            ))->formatDeclaration();
            $calls = [[
                'kind' => 'result',
                'call' => $canonicalCall,
                'arguments' => array_map(
                    static fn(mixed $value): string => ContractSampleNormalizer::printable($value),
                    $arguments,
                ),
            ]];

            $invokeMethod = static function (mixed ...$arguments) use ($method, $receiverMethod, $runtimeReceiver): mixed {
                if ($receiverMethod !== null && $runtimeReceiver !== null) {
                    return $receiverMethod($runtimeReceiver, ...$arguments);
                }

                return $method(...$arguments);
            };

            try {
                $observed = $invokeMethod(...$runtimeArguments);
            } catch (Throwable $exception) {
                $checked++;
                $failed++;
                $error = $exception::class . ': ' . $exception->getMessage();
                $calls[0]['error'] = $error;
                $failure = [
                    'index' => $index,
                    'kind' => 'php_error',
                    'assignments' => $printableAssignments,
                    ...($receiverPrintable !== null ? ['receiver' => $receiverPrintable] : []),
                    'error' => $error,
                    'calls' => $calls,
                ];

                break;
            }

            $resultProblem = $this->resultTypeProblem($contract, $observed);

            if ($resultProblem !== null) {
                $calls[0]['result'] = ContractSampleNormalizer::printable($observed);
                $checked++;
                $failed++;
                $failure = [
                    'index' => $index,
                    'kind' => 'return_type',
                    'assignments' => $printableAssignments,
                    ...($receiverPrintable !== null ? ['receiver' => $receiverPrintable] : []),
                    'observed' => ContractSampleNormalizer::printable($observed),
                    'result' => ContractSampleNormalizer::printable($observed),
                    'problem' => $resultProblem,
                    'calls' => $calls,
                ];

                break;
            }

            try {
                $modelResult = $this->runtimeToModelValue(
                    $contract->result->type,
                    $contract->result->enumClass,
                    $observed,
                    $contract->result->valueObjectClass,
                );
            } catch (Throwable $exception) {
                $error = $exception::class . ': ' . $exception->getMessage();
                $calls[0]['error'] = $error;
                $checked++;
                $failed++;
                $failure = [
                    'index' => $index,
                    'kind' => 'php_error',
                    'assignments' => $printableAssignments,
                    ...($receiverPrintable !== null ? ['receiver' => $receiverPrintable] : []),
                    'error' => $error,
                    'calls' => $calls,
                ];

                break;
            }

            $calls[0]['result'] = ContractSampleNormalizer::printable($modelResult);
            $observedPrintable = ContractSampleNormalizer::printable($modelResult);
            $failedInvariant = null;
            $failedInvariantPhase = null;

            if ($resultInvariants && $modelResult instanceof ValueObjectValue) {
                $violation = $this->contractInvariants()->firstViolation($modelResult, 'result');

                if ($violation !== null) {
                    $failedInvariant = $violation;
                    $failedInvariantPhase = 'result';
                }
            }

            if ($failedInvariant === null && $receiverInvariants
                && $this->contractInvariants()->classCanChange($receiver->class)) {
                try {
                    $postReceiverModel = $this->contractInvariants()->modelForObject($runtimeReceiver, $receiver->class);
                    $violation = $this->contractInvariants()->firstViolation($postReceiverModel, 'receiver (after call)');

                    if ($violation !== null) {
                        $failedInvariant = $violation;
                        $failedInvariantPhase = 'receiver_after_call';
                    }
                } catch (Throwable $exception) {
                    $checked++;
                    $failed++;
                    $error = $exception::class . ': ' . $exception->getMessage();
                    $failure = [
                        'index' => $index,
                        'kind' => 'invariant',
                        'phase' => 'receiver_after_call',
                        'assignments' => $printableAssignments,
                        ...($receiverPrintable !== null ? ['receiver' => $receiverPrintable] : []),
                        'result' => $observedPrintable,
                        'observed' => $observedPrintable,
                        'problem' => 'could not read receiver fields after the call for invariant check: ' . $error,
                        'error' => $error,
                        'calls' => $calls,
                    ];

                    break;
                }
            }

            if ($failedInvariant !== null) {
                $checked++;
                $failed++;
                $invariant = $failedInvariant['invariant'];
                $failure = [
                    'index' => $index,
                    'kind' => 'invariant',
                    'phase' => $failedInvariantPhase,
                    'assignments' => $printableAssignments,
                    ...($receiverPrintable !== null ? ['receiver' => $receiverPrintable] : []),
                    'result' => $observedPrintable,
                    'observed' => $observedPrintable,
                    'clause' => $invariant->format(),
                    'clauseLocation' => $invariant->span->format(),
                    'problem' => $failedInvariant['problem']
                        ?? ($failedInvariantPhase === 'result' ? 'returned object violates invariant ' : 'receiver violates invariant after the call ')
                            . $invariant->format() . ' on ' . $failedInvariant['path'],
                    'calls' => $calls,
                ];

                break;
            }

            $ensuresAssignments = [...$normalized, ResultExpression::ASSIGNMENT_KEY => $modelResult];
            $failedClause = null;
            $discard = null;
            $callFailure = null;

            foreach ($contract->ensures as $clause) {
                $failedClause = $clause;

                try {
                    $value = $this->evaluateConditionWithCalls(
                        $clause->expression,
                        $ensuresAssignments,
                        $contract,
                        $method,
                        $calls,
                        $receiverMethod,
                        $runtimeReceiver,
                        $receiverModel,
                    );
                } catch (ContractInputDiscarded $exception) {
                    $discard = $exception;

                    break;
                } catch (ContractMethodCallFailed $exception) {
                    $callFailure = $exception;

                    break;
                }

                if ($value !== true) {
                    break;
                }

                $failedClause = null;
            }

            if ($discard !== null) {
                $discarded++;
                $discardedEntries[] = [
                    'index' => $index,
                    'assignments' => $printableAssignments,
                    'call' => $discard->call,
                    'arguments' => $discard->arguments,
                    'violatedRequire' => $discard->violatedRequire,
                    'requireLocation' => $discard->requireSpan->format(),
                ];

                continue;
            }

            $checked++;

            if ($callFailure !== null) {
                $failed++;
                $failure = [
                    'index' => $index,
                    'kind' => $callFailure->failureKind === 'return_type' ? 'return_type' : 'php_error',
                    'assignments' => $printableAssignments,
                    ...($receiverPrintable !== null ? ['receiver' => $receiverPrintable] : []),
                    'result' => $observedPrintable,
                    'observed' => $observedPrintable,
                    'problem' => $callFailure->getMessage(),
                    'error' => $callFailure->getMessage(),
                    'clause' => $failedClause->format(),
                    'clauseLocation' => $failedClause->span->format(),
                    'calls' => $calls,
                ];

                break;
            }

            if ($failedClause !== null) {
                $failed++;
                $failure = [
                    'index' => $index,
                    'kind' => 'postcondition',
                    'assignments' => $printableAssignments,
                    ...($receiverPrintable !== null ? ['receiver' => $receiverPrintable] : []),
                    'result' => $observedPrintable,
                    'clause' => $failedClause->format(),
                    'clauseLocation' => $failedClause->span->format(),
                    'calls' => $calls,
                ];

                break;
            }

            $passed++;
        }

        $exhaustive = $exhaustiveDomainSize !== null && count($attemptedKeys) >= $exhaustiveDomainSize;
        $baseDetails = [
            'checkedSamples' => $checked,
            'passedSamples' => $passed,
            'failedSamples' => $failed,
            'skippedSamples' => $skipped,
            'discardedSamples' => $discarded,
            'inputCount' => $totalInputs,
            'minimumCheckedSamples' => self::MINIMUM_CHECKED_SAMPLES,
            'exhaustiveDomain' => $exhaustive,
            ...($seed !== null ? ['seed' => $seed] : []),
        ];

        if ($discardedEntries !== []) {
            $baseDetails['discarded'] = $discardedEntries;
        }

        if ($notes !== []) {
            $baseDetails['notes'] = $notes;
        }

        if ($failure !== null) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::SampledPhpCheck,
                status: VerificationOutcomeStatus::Refuted,
                contract: $contract,
                assumptions: $assumptions,
                summary: sprintf(
                    'Sampled PHP check refuted the contract for %s on sample index %d (%s): %s; inputs=%d checked=%d passed=%d failed=%d skipped=%d discarded=%d%s. This is a test with sampled evidence, not a proof.',
                    $contract->target(),
                    $failure['index'],
                    $failure['kind'],
                    ContractFailureDescription::summary($failure),
                    $totalInputs,
                    $checked,
                    $passed,
                    $failed,
                    $skipped,
                    $discarded,
                    $seed !== null ? ' seed=' . $seed : '',
                ),
                failureLocation: $contract->source->span,
                experimental: false,
                details: [
                    ...$baseDetails,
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
                summary: sprintf(
                    'Too few inputs satisfied the contract preconditions for %s: checked=0 skipped=%d discarded=%d inputs=%d%s; no sampled PHP evidence was produced. This is a test with sampled evidence, not a proof.',
                    $contract->target(),
                    $skipped,
                    $discarded,
                    $totalInputs,
                    $seed !== null ? ' seed=' . $seed : '',
                ),
                failureLocation: $contract->source->span,
                experimental: false,
                details: $baseDetails,
            );
        }

        if ($inputCount !== null && ! $exhaustive && $checked < self::MINIMUM_CHECKED_SAMPLES) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::SampledPhpCheck,
                status: VerificationOutcomeStatus::Unsupported,
                contract: $contract,
                assumptions: $assumptions,
                summary: sprintf(
                    'Too few inputs satisfied the contract preconditions for %s: checked=%d minimum=%d skipped=%d discarded=%d inputs=%d%s; the finite input domain was not exhausted and no sampled PHP evidence was accepted. Add inputs, widen accepted constructor/factory inputs or relax Requires. This is a test with sampled evidence, not a proof.',
                    $contract->target(),
                    $checked,
                    self::MINIMUM_CHECKED_SAMPLES,
                    $skipped,
                    $discarded,
                    $totalInputs,
                    $seed !== null ? ' seed=' . $seed : '',
                ),
                failureLocation: $contract->source->span,
                experimental: false,
                details: $baseDetails,
            );
        }

        return new ContractEvidence(
            kind: ContractEvidenceKind::SampledPhpCheck,
            status: VerificationOutcomeStatus::Unknown,
            contract: $contract,
            assumptions: $assumptions,
            summary: sprintf(
                'Sampled PHP check passed %d/%d samples for %s%s; inputs=%d skipped=%d discarded=%d%s; sampled checks are not a universal proof (this is a test, not a proof).',
                $passed,
                $checked,
                $contract->target(),
                $discarded > 0
                    ? ($constructionDiscarded === 0 ? ' with discarded extra-call inputs' : ' with discarded inputs')
                    : '',
                $totalInputs,
                $skipped,
                $discarded,
                $seed !== null ? ' seed=' . $seed : '',
            ),
            experimental: false,
            details: [
                ...$baseDetails,
                'sampledPassed' => true,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $ensuresAssignments
     * @param  list<array<string, mixed>>  $calls
     */
    private function evaluateConditionWithCalls(
        Expression $expression,
        array $ensuresAssignments,
        MethodContract $contract,
        Closure $method,
        array &$calls,
        ?Closure $receiverMethod = null,
        ?object $runtimeReceiver = null,
        mixed $receiverModel = null,
    ): mixed {
        $invoke = function (MethodCallExpression $call, array $arguments) use ($contract, $method, &$calls, $receiverMethod, $runtimeReceiver, $receiverModel): BigInteger|bool|EnumValue|ValueObjectValue {
            $callAssignments = [];

            if ($receiverModel !== null) {
                $callAssignments[ThisExpression::ASSIGNMENT_KEY] = $receiverModel;
            }

            foreach ($contract->parameters as $index => $parameter) {
                $callAssignments[$parameter->name] = $arguments[$index];
            }

            $violatedRequire = $this->firstFalseClause($contract->requires, $callAssignments);

            if ($violatedRequire !== null) {
                throw new ContractInputDiscarded(
                    $call->formatDeclaration(),
                    ContractSampleNormalizer::printableValues($arguments),
                    $violatedRequire->format(),
                    $violatedRequire->span,
                );
            }

            $printableArguments = ContractSampleNormalizer::printableValues($arguments);
            $runtimeArguments = [];

            try {
                foreach ($contract->parameters as $index => $parameter) {
                    $runtimeArguments[] = $this->runtimeArgument($parameter, $arguments[$index]);
                }
            } catch (Throwable $exception) {
                $error = $exception::class . ': ' . $exception->getMessage();
                $calls[] = [
                    'kind' => 'extra',
                    'call' => $call->formatDeclaration(),
                    'arguments' => $printableArguments,
                    'error' => $error,
                ];

                throw new ContractMethodCallFailed(
                    'php_error',
                    sprintf('extra method call %s could not receive arguments: %s', $call->formatDeclaration(), $error),
                );
            }

            try {
                $rawResult = $receiverMethod !== null && $runtimeReceiver !== null
                    ? $receiverMethod($runtimeReceiver, ...$runtimeArguments)
                    : $method(...$runtimeArguments);
            } catch (Throwable $exception) {
                $error = $exception::class . ': ' . $exception->getMessage();
                $calls[] = [
                    'kind' => 'extra',
                    'call' => $call->formatDeclaration(),
                    'arguments' => $printableArguments,
                    'error' => $error,
                ];

                throw new ContractMethodCallFailed(
                    'php_error',
                    sprintf('extra method call %s threw %s', $call->formatDeclaration(), $error),
                );
            }

            $problem = $this->callResultTypeProblem($call->type, $call->enumClass, $rawResult, $call->valueObjectClass);

            if ($problem !== null) {
                $calls[] = [
                    'kind' => 'extra',
                    'call' => $call->formatDeclaration(),
                    'arguments' => $printableArguments,
                    'result' => ContractSampleNormalizer::printable($rawResult),
                ];

                throw new ContractMethodCallFailed(
                    'return_type',
                    sprintf('extra method call %s %s', $call->formatDeclaration(), $problem),
                );
            }

            try {
                $modelResult = $this->runtimeToModelValue($call->type, $call->enumClass, $rawResult, $call->valueObjectClass);
            } catch (Throwable $exception) {
                $calls[] = [
                    'kind' => 'extra',
                    'call' => $call->formatDeclaration(),
                    'arguments' => $printableArguments,
                    'result' => ContractSampleNormalizer::printable($rawResult),
                ];

                throw new ContractMethodCallFailed(
                    'php_error',
                    sprintf('extra method call %s returned an unreadable result: %s', $call->formatDeclaration(), $exception->getMessage()),
                );
            }

            $calls[] = [
                'kind' => 'extra',
                'call' => $call->formatDeclaration(),
                'arguments' => $printableArguments,
                'result' => ContractSampleNormalizer::printable($modelResult),
            ];

            return $modelResult;
        };

        return $this->semantics->evaluate($expression, $ensuresAssignments, $invoke);
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array<string, mixed>
     */
    private function printableAssignments(array $normalized, ?ContractReceiver $receiver): array
    {
        $printable = ContractSampleNormalizer::printableAssignments($normalized);

        if ($receiver !== null && ! $receiver->isNontrivial()) {
            unset($printable[ThisExpression::ASSIGNMENT_KEY]);
        }

        return $printable;
    }

    private function runtimeReceiver(ContractReceiver $receiver, mixed $model): object
    {
        if ($receiver->isEnum) {
            if (! $model instanceof \UnitEnum || $model::class !== $receiver->class) {
                throw new InvalidArgumentException("Receiver \$this for {$receiver->class} is not a case of that enum.");
            }

            return $model;
        }

        if (! $model instanceof ValueObjectValue) {
            throw new InvalidArgumentException("Receiver \$this for {$receiver->class} is not a mapped value-object value.");
        }

        return $model->toObject($this->mappings);
    }

    private function assertEnsuresReceiverFieldsReadonly(MethodContract $contract, ?ContractReceiver $receiver): void
    {
        if ($contract->isConstructor) {
            return;
        }

        foreach ($contract->ensures as $clause) {
            $fieldAccesses = [];
            $this->collectThisFieldAccesses($clause->expression, $fieldAccesses);

            foreach ($fieldAccesses as $fieldAccess) {
                if ($receiver === null) {
                    throw new InvalidArgumentException(
                        '$this is not available in a static method contract; static methods have no receiver object.',
                    );
                }

                $resolved = ContractMemberResolver::resolveField(
                    $receiver->class,
                    $fieldAccess->fieldName,
                    $this->mappings,
                    requireReadonly: true,
                    isReceiver: true,
                    clauseIsEnsures: true,
                );

                if ($resolved->isError()) {
                    throw new InvalidArgumentException((string) $resolved->errorMessage);
                }
            }
        }
    }

    /**
     * @param  list<FieldAccessExpression>  $fieldAccesses
     */
    private function collectThisFieldAccesses(Expression $expression, array &$fieldAccesses): void
    {
        if ($expression instanceof FieldAccessExpression) {
            if ($expression->object instanceof ThisExpression) {
                $fieldAccesses[] = $expression;
            }

            $this->collectThisFieldAccesses($expression->object, $fieldAccesses);

            return;
        }

        if ($expression instanceof BinaryExpression) {
            $this->collectThisFieldAccesses($expression->left, $fieldAccesses);
            $this->collectThisFieldAccesses($expression->right, $fieldAccesses);

            return;
        }

        if ($expression instanceof MatchExpression) {
            $this->collectThisFieldAccesses($expression->subject, $fieldAccesses);

            foreach ($expression->arms as $arm) {
                $this->collectThisFieldAccesses($arm->result, $fieldAccesses);
            }

            return;
        }

        if ($expression instanceof MethodCallExpression) {
            foreach ($expression->arguments as $argument) {
                $this->collectThisFieldAccesses($argument, $fieldAccesses);
            }
        }
    }

    /**
     * @return int|bool|object
     */
    private function runtimeArgument(
        \Pest\Formal\Contract\ContractParameter $parameter,
        BigInteger|int|bool|EnumValue|\UnitEnum|ValueObjectValue $value,
    ): int|bool|object {
        if ($parameter->type === ExpressionType::ValueObject) {
            if (! $value instanceof ValueObjectValue) {
                throw new InvalidArgumentException("Call argument for \${$parameter->name} is not a mapped value-object value.");
            }

            return $value->toObject($this->mappings);
        }

        if ($parameter->type === ExpressionType::Integer) {
            if ($value instanceof BigInteger) {
                return $value->toInt($parameter->name);
            }

            if (is_int($value)) {
                return $value;
            }

            throw new InvalidArgumentException("Call argument for \${$parameter->name} is not an integer.");
        }

        if ($parameter->type === ExpressionType::Boolean) {
            if (! is_bool($value)) {
                throw new InvalidArgumentException("Call argument for \${$parameter->name} is not a bool.");
            }

            return $value;
        }

        if ($value instanceof \UnitEnum && $value::class === $parameter->enumClass) {
            return $value;
        }

        if (! $value instanceof EnumValue || $value->enumClass !== $parameter->enumClass) {
            throw new InvalidArgumentException("Call argument for \${$parameter->name} is not an enum case of " . $parameter->enumClass . '.');
        }

        $class = $parameter->enumClass;

        foreach ($class::cases() as $case) {
            if ($case->name === $value->caseName) {
                return $case;
            }
        }

        throw new InvalidArgumentException("Call argument for \${$parameter->name} names unknown enum case {$value->describe()}.");
    }

    private function runtimeToModelValue(
        ExpressionType $type,
        ?string $enumClass,
        mixed $raw,
        ?string $valueObjectClass = null,
    ): BigInteger|bool|EnumValue|ValueObjectValue {
        if ($type === ExpressionType::ValueObject) {
            $class = (string) $valueObjectClass;

            if (! is_object($raw) || ! is_a($raw, $class)) {
                throw new InvalidArgumentException("Expected value object {$class}.");
            }

            $mapping = ContractValueObjects::mappingFor($class, $this->mappings);

            if ($mapping === null) {
                throw new InvalidArgumentException("No value-object mapping is registered for {$class}.");
            }

            try {
                return ValueObjectValue::fromObject(
                    $raw,
                    $this->mappings ?? new ValueObjectMappingRegistry(),
                    $mapping,
                );
            } catch (DomainDefinitionException $exception) {
                throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
            }
        }

        if ($type === ExpressionType::Integer) {
            if (! is_int($raw)) {
                throw new InvalidArgumentException('Expected int runtime value.');
            }

            return BigInteger::fromInt($raw);
        }

        if ($type === ExpressionType::Boolean) {
            if (! is_bool($raw)) {
                throw new InvalidArgumentException('Expected bool runtime value.');
            }

            return $raw;
        }

        if (! $raw instanceof \UnitEnum || $raw::class !== $enumClass) {
            throw new InvalidArgumentException("Expected enum case of {$enumClass}.");
        }

        return new EnumValue($raw::class, $raw->name);
    }

    private function callResultTypeProblem(
        ExpressionType $type,
        ?string $enumClass,
        mixed $observed,
        ?string $valueObjectClass = null,
    ): ?string {
        if ($type === ExpressionType::ValueObject) {
            $class = (string) $valueObjectClass;

            if (! is_object($observed) || ! is_a($observed, $class)) {
                return 'expected a value object of ' . $class . ', observed ' . get_debug_type($observed);
            }

            return null;
        }

        if ($type === ExpressionType::Integer && ! is_int($observed)) {
            return 'expected an int result, observed ' . get_debug_type($observed);
        }

        if ($type === ExpressionType::Boolean && ! is_bool($observed)) {
            return 'expected a bool result, observed ' . get_debug_type($observed);
        }

        if ($type === ExpressionType::Enum
            && (! $observed instanceof \UnitEnum || $observed::class !== $enumClass)) {
            return 'expected an enum case of ' . (string) $enumClass . ', observed ' . get_debug_type($observed);
        }

        return null;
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

        $correspondenceProblem = $this->translatedExtractionCorrespondenceProblem($contract, $extraction, $currentSource);

        if ($correspondenceProblem !== null) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::TranslatedObligation,
                status: VerificationOutcomeStatus::InvalidSpecification,
                contract: $contract,
                assumptions: $assumptions,
                summary: "Translated obligation did not verify: extracted source does not correspond to contract {$contract->target()}: {$correspondenceProblem}",
                failureLocation: $contract->source->span,
                experimental: false,
                details: [
                    'translationDecision' => $assessment->decision->value,
                    'extractionStatus' => $extraction->status->value,
                    'underlyingVerificationStatus' => $result?->status->value,
                    'extractionTarget' => $extraction->source->target(),
                    'contractTarget' => $contract->source->target(),
                    'correspondenceProblem' => $correspondenceProblem,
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
            default => 'Translated obligation did not verify: ' . ($result->message ?? $result->status->value),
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

    private function translatedExtractionCorrespondenceProblem(
        MethodContract $contract,
        MethodExtraction $extraction,
        ?MethodSource $currentSource,
    ): ?string {
        $problem = $this->methodSourceCorrespondenceProblem($extraction->source, $contract->source, 'contract source');

        if ($problem !== null) {
            return $problem;
        }

        if ($currentSource !== null) {
            $problem = $this->methodSourceCorrespondenceProblem($extraction->source, $currentSource, 'current source');

            if ($problem !== null) {
                return $problem;
            }
        }

        $parameters = $contract->parameters;

        if (count($extraction->bindings) !== count($parameters)) {
            return sprintf(
                'extraction has %d binding(s) but contract has %d parameter(s)',
                count($extraction->bindings),
                count($parameters),
            );
        }

        foreach ($parameters as $index => $parameter) {
            $binding = $extraction->bindings[$index] ?? null;

            if ($binding === null) {
                return "extraction is missing binding for contract parameter \${$parameter->name}";
            }

            if ($binding->name !== $parameter->name) {
                return "extraction binding {$index} is \${$binding->name}, contract parameter is \${$parameter->name}";
            }

            if ($binding->type !== $parameter->type) {
                return "extraction binding \${$binding->name} has type {$binding->type->value}, contract parameter has type {$parameter->type->value}";
            }
        }

        if ($extraction->expression === null) {
            return 'extraction has no expression for the translated obligation';
        }

        if ($extraction->expression->type() !== $contract->result->type) {
            return "extraction expression has type {$extraction->expression->type()->value}, contract result has type {$contract->result->type->value}";
        }

        return null;
    }

    private function methodSourceCorrespondenceProblem(
        MethodSource $actual,
        MethodSource $expected,
        string $label,
    ): ?string {
        if (strcasecmp($actual->className, $expected->className) !== 0
            || strcasecmp($actual->methodName, $expected->methodName) !== 0) {
            return "extracted source target {$actual->target()} does not match {$label} target {$expected->target()}";
        }

        $change = $actual->changesFrom($expected);

        if ($change->hasChanged()) {
            return "extracted source {$actual->target()} does not match {$label} {$expected->target()} ({$change->describe()})";
        }

        return null;
    }

    private function arithmeticSafetyCorrespondenceProblem(
        ArithmeticSafetySpecification $specification,
        ArithmeticSafetyReport $report,
    ): ?string {
        $reported = $report->specification;

        if ($reported->name !== $specification->name) {
            return "report specification name \"{$reported->name}\" does not match \"{$specification->name}\"";
        }

        if (! $this->modelBindingsEqual($specification->bindings, $reported->bindings)) {
            return 'report specification bindings do not match the supplied specification';
        }

        if (! $this->arithmeticExpressionsEqual($specification->expression, $reported->expression)) {
            return 'report specification expression does not match the supplied specification';
        }

        if (\Pest\Formal\Expression\ExpressionCanonicalizer::canonical($specification->precondition)
            !== \Pest\Formal\Expression\ExpressionCanonicalizer::canonical($reported->precondition)) {
            return 'report specification precondition does not match the supplied specification';
        }

        $expected = (new ArithmeticSafetyObligationGenerator())->generate($specification);

        if ($report->generated->specificationName !== $expected->specificationName
            || $report->generated->expression !== $expected->expression
            || $report->generated->precondition !== $expected->precondition) {
            return 'report generated metadata does not match the supplied specification';
        }

        if (count($report->results) !== count($expected->obligations)) {
            return sprintf(
                'report has %d result(s) but the specification generates %d obligation(s)',
                count($report->results),
                count($expected->obligations),
            );
        }

        foreach ($expected->obligations as $index => $obligation) {
            $result = $report->results[$index] ?? null;

            if ($result === null) {
                return "report is missing a result for generated obligation {$obligation->declaration}";
            }

            if (! $this->arithmeticObligationsEqual($result->obligation, $obligation)) {
                return "report result {$index} does not match generated obligation {$obligation->declaration}";
            }

            if ($result->verification->declaration !== $obligation->declaration
                || $result->verification->expectedProposition !== $obligation->proposition) {
                return "report verification result {$index} does not match generated obligation {$obligation->declaration}";
            }
        }

        return null;
    }

    /**
     * @param  list<VariableBinding>  $expected
     * @param  list<VariableBinding>  $actual
     */
    private function modelBindingsEqual(array $expected, array $actual): bool
    {
        if (count($expected) !== count($actual)) {
            return false;
        }

        foreach ($expected as $index => $binding) {
            $other = $actual[$index] ?? null;

            if (! $other instanceof VariableBinding) {
                return false;
            }

            if ($binding->name !== $other->name || $binding->type !== $other->type) {
                return false;
            }

            $leftEnum = $binding->enumClass;
            $rightEnum = $other->enumClass;

            if ($leftEnum === null || $rightEnum === null) {
                if ($leftEnum !== $rightEnum) {
                    return false;
                }

                continue;
            }

            if (strcasecmp($leftEnum, $rightEnum) !== 0) {
                return false;
            }
        }

        return true;
    }

    private function arithmeticExpressionsEqual(
        \Pest\Formal\Arithmetic\ArithmeticExpression $expected,
        \Pest\Formal\Arithmetic\ArithmeticExpression $actual,
    ): bool {
        if ($expected instanceof \Pest\Formal\Arithmetic\ArithmeticLiteral) {
            return $actual instanceof \Pest\Formal\Arithmetic\ArithmeticLiteral
                && $expected->value === $actual->value;
        }

        if ($expected instanceof \Pest\Formal\Arithmetic\ArithmeticVariable) {
            return $actual instanceof \Pest\Formal\Arithmetic\ArithmeticVariable
                && $expected->name === $actual->name;
        }

        if ($expected instanceof \Pest\Formal\Arithmetic\ArithmeticBinary) {
            return $actual instanceof \Pest\Formal\Arithmetic\ArithmeticBinary
                && $expected->operation === $actual->operation
                && $this->arithmeticExpressionsEqual($expected->left, $actual->left)
                && $this->arithmeticExpressionsEqual($expected->right, $actual->right);
        }

        return false;
    }

    private function arithmeticObligationsEqual(
        ArithmeticSafetyObligation $actual,
        ArithmeticSafetyObligation $expected,
    ): bool {
        return $actual->kind === $expected->kind
            && $actual->path === $expected->path
            && $actual->theorem === $expected->theorem
            && $actual->declaration === $expected->declaration
            && $actual->proposition === $expected->proposition
            && $actual->description === $expected->description
            && $actual->module === $expected->module
            && $actual->source === $expected->source;
    }

    private function modelProofCorrespondenceProblem(MethodContract $contract, PropertySpecification $property): ?string
    {
        $contractParameters = [];

        foreach ($contract->parameters as $parameter) {
            $contractParameters[$parameter->name] = $parameter;
        }

        $bindings = [];
        $resultBinding = null;

        foreach ($property->bindings as $binding) {
            $bindings[$binding->name] = $binding;

            if (isset($contractParameters[$binding->name])) {
                $parameter = $contractParameters[$binding->name];

                if ($binding->type !== $parameter->type) {
                    return "property binding \${$binding->name} has type {$binding->type->value}, contract parameter has type {$parameter->type->value}";
                }

                if ($binding->type === ExpressionType::Enum && $binding->enumClass !== $parameter->enumClass) {
                    return "property binding \${$binding->name} has enum type " . (string) $binding->enumClass
                        . ', contract parameter has enum type ' . (string) $parameter->enumClass;
                }

                continue;
            }

            if ($resultBinding !== null) {
                return "property binding \${$binding->name} is not a parameter of the contract";
            }

            $resultBinding = $binding;
        }

        $ensuresReferenceResult = false;

        foreach ($contract->ensures as $clause) {
            if ($this->expressionReferencesResult($clause->expression)) {
                $ensuresReferenceResult = true;
            }
        }

        if ($resultBinding !== null && $resultBinding->type !== $contract->result->type) {
            return "property result binding has type {$resultBinding->type->value}, contract result has type {$contract->result->type->value} (binding \${$resultBinding->name})";
        }

        if ($resultBinding !== null
            && $resultBinding->type === ExpressionType::Enum
            && $resultBinding->enumClass !== $contract->result->enumClass) {
            return "property result binding has enum type " . (string) $resultBinding->enumClass
                . ', contract result has enum type ' . (string) $contract->result->enumClass
                . " (binding \${$resultBinding->name})";
        }

        foreach ($contract->parameters as $parameter) {
            if (! isset($bindings[$parameter->name])) {
                return "property is missing contract parameter \${$parameter->name}";
            }

            if ($bindings[$parameter->name]->type !== $parameter->type) {
                return "property binding \${$parameter->name} has type {$bindings[$parameter->name]->type->value}, contract parameter has type {$parameter->type->value}";
            }

            if ($parameter->type === ExpressionType::Enum
                && $bindings[$parameter->name]->enumClass !== $parameter->enumClass) {
                return "property binding \${$parameter->name} has enum type " . (string) $bindings[$parameter->name]->enumClass
                    . ', contract parameter has enum type ' . (string) $parameter->enumClass;
            }
        }

        if ($ensuresReferenceResult && $resultBinding === null) {
            return 'property is missing a contract result binding referenced by contract Ensures';
        }

        $aliases = $resultBinding === null
            ? []
            : [$resultBinding->name => \Pest\Formal\Expression\ExpressionCanonicalizer::resultMarker($contract->result->type, $contract->result->enumClass, $contract->result->valueObjectClass)];

        $ensuresConjuncts = [];

        foreach ($contract->ensures as $clause) {
            $ensuresConjuncts = [
                ...$ensuresConjuncts,
                ...$this->conjunctionCanonical($clause->expression),
            ];
        }

        $requiresConjuncts = [];

        foreach ($contract->requires as $clause) {
            $requiresConjuncts = [
                ...$requiresConjuncts,
                ...$this->conjunctionCanonical($clause->expression),
            ];
        }

        $propertyConjuncts = $this->conjunctionCanonical($property->assumption, $aliases);

        foreach ($requiresConjuncts as $clause) {
            if (! in_array($clause, $propertyConjuncts, true)) {
                return "property assumption does not include contract Requires clause {$clause}";
            }
        }

        foreach ($propertyConjuncts as $conjunct) {
            if ($conjunct === 'bool:true') {
                continue;
            }

            if (! in_array($conjunct, $requiresConjuncts, true)) {
                return "property assumption clause {$conjunct} does not correspond to a contract Requires clause";
            }
        }

        $conclusionConjuncts = $this->conjunctionCanonical($property->conclusion, $aliases);
        $expectedConclusions = array_values(array_unique($ensuresConjuncts));
        $actualConclusions = array_values(array_unique($conclusionConjuncts));
        sort($expectedConclusions, SORT_STRING);
        sort($actualConclusions, SORT_STRING);

        if ($actualConclusions !== $expectedConclusions) {
            $expected = $expectedConclusions === [] ? 'bool:true' : implode(' && ', $expectedConclusions);
            $actual = $actualConclusions === [] ? 'bool:true' : implode(' && ', $actualConclusions);

            return "property conclusion {$actual} does not correspond to contract Ensures {$expected}";
        }

        return null;
    }

    private function contractUsesValueObjects(MethodContract $contract): bool
    {
        if ($contract->result->type === ExpressionType::ValueObject) {
            return true;
        }

        foreach ($contract->parameters as $parameter) {
            if ($parameter->type === ExpressionType::ValueObject) {
                return true;
            }
        }

        foreach ($contract->clauses() as $clause) {
            if ($this->expressionUsesValueObjects($clause->expression)) {
                return true;
            }
        }

        return false;
    }

    private function expressionUsesValueObjects(Expression $expression): bool
    {
        if ($expression instanceof FieldAccessExpression || $expression->type() === ExpressionType::ValueObject) {
            return true;
        }

        if ($expression instanceof MethodCallExpression) {
            foreach ($expression->arguments as $argument) {
                if ($this->expressionUsesValueObjects($argument)) {
                    return true;
                }
            }

            return false;
        }

        if ($expression instanceof BinaryExpression) {
            return $this->expressionUsesValueObjects($expression->left)
                || $this->expressionUsesValueObjects($expression->right);
        }

        if ($expression instanceof MatchExpression) {
            if ($this->expressionUsesValueObjects($expression->subject)) {
                return true;
            }

            foreach ($expression->arms as $arm) {
                if ($this->expressionUsesValueObjects($arm->result)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function firstReceiverUse(MethodContract $contract): ?Expression
    {
        foreach ($contract->clauses() as $clause) {
            if ($this->expressionUsesThis($clause->expression)) {
                return $clause->expression;
            }
        }

        return null;
    }

    private function expressionUsesThis(Expression $expression): bool
    {
        if ($expression instanceof ThisExpression) {
            return true;
        }

        if ($expression instanceof FieldAccessExpression) {
            return $this->expressionUsesThis($expression->object);
        }

        if ($expression instanceof MethodCallExpression) {
            foreach ($expression->arguments as $argument) {
                if ($this->expressionUsesThis($argument)) {
                    return true;
                }
            }

            return false;
        }

        if ($expression instanceof BinaryExpression) {
            return $this->expressionUsesThis($expression->left)
                || $this->expressionUsesThis($expression->right);
        }

        if ($expression instanceof MatchExpression) {
            if ($this->expressionUsesThis($expression->subject)) {
                return true;
            }

            foreach ($expression->arms as $arm) {
                if ($this->expressionUsesThis($arm->result)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function expressionReferencesResult(Expression $expression): bool
    {
        if ($expression instanceof ResultExpression) {
            return true;
        }

        if ($expression instanceof FieldAccessExpression) {
            return $this->expressionReferencesResult($expression->object);
        }

        if ($expression instanceof MethodCallExpression) {
            foreach ($expression->arguments as $argument) {
                if ($this->expressionReferencesResult($argument)) {
                    return true;
                }
            }

            return false;
        }

        if ($expression instanceof BinaryExpression) {
            return $this->expressionReferencesResult($expression->left)
                || $this->expressionReferencesResult($expression->right);
        }

        if ($expression instanceof MatchExpression) {
            if ($this->expressionReferencesResult($expression->subject)) {
                return true;
            }

            foreach ($expression->arms as $arm) {
                if ($this->expressionReferencesResult($arm->result)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, string>  $aliases
     * @return list<string>
     */
    private function conjunctionCanonical(Expression $expression, array $aliases = []): array
    {
        if ($expression instanceof BinaryExpression && $expression->operator === BinaryOperator::And) {
            return [...$this->conjunctionCanonical($expression->left, $aliases), ...$this->conjunctionCanonical($expression->right, $aliases)];
        }

        if ($expression instanceof BooleanLiteral && $expression->value) {
            return [];
        }

        return [\Pest\Formal\Expression\ExpressionCanonicalizer::canonical($expression, $aliases)];
    }

    private function expectedTranslatedObligation(MethodContract $contract, MethodExtraction $extraction): GeneratedObligation
    {
        if ($extraction->expression === null) {
            throw new InvalidArgumentException('Translated obligation requires an extracted method expression.');
        }

        $requires = array_map(
            static fn(ContractClause $clause): Expression => $clause->expression,
            $contract->requires,
        );
        $ensures = array_map(
            fn(ContractClause $clause): Expression => $this->substituteResult($clause->expression, $extraction->expression),
            $contract->ensures,
        );
        $property = new PropertySpecification(
            name: 'translated ' . $contract->target(),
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
        if ($expression instanceof ResultExpression) {
            return $replacement;
        }

        if ($expression instanceof VariableReference) {
            return $expression;
        }

        if ($expression instanceof FieldAccessExpression) {
            return new FieldAccessExpression(
                object: $this->substituteResult($expression->object, $replacement),
                fieldName: $expression->fieldName,
                type: $expression->type,
                enumClass: $expression->enumClass,
                valueObjectClass: $expression->valueObjectClass,
                span: $expression->span(),
                runtimeFieldName: $expression->runtimeFieldName,
            );
        }

        if ($expression instanceof MethodCallExpression) {
            throw new InvalidArgumentException(
                "Extra method call {$expression->formatDeclaration()} in a contract condition has no translation to Lean.",
            );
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
                    fn(MatchArm $arm): MatchArm => new MatchArm(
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
            || $expression instanceof EnumCaseReference
            || $expression instanceof ThisExpression) {
            return $expression;
        }

        throw new InvalidArgumentException('Unsupported expression in translated obligation substitution: ' . get_class($expression));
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
            summary: 'Method source changed since the contract was recorded (' . $change->describe() . '); re-discover or revalidate the contract before using this evidence.',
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
        return $this->callResultTypeProblem(
            $contract->result->type,
            $contract->result->enumClass,
            $observed,
            $contract->result->valueObjectClass,
        );
    }

    /**
     * @return list<MethodCallExpression>
     */
    private function extraMethodCalls(MethodContract $contract): array
    {
        $calls = [];

        foreach ($contract->clauses() as $clause) {
            $this->collectExtraMethodCalls($clause->expression, $calls);
        }

        return $calls;
    }

    /**
     * @param  list<MethodCallExpression>  $calls
     */
    private function collectExtraMethodCalls(Expression $expression, array &$calls): void
    {
        if ($expression instanceof FieldAccessExpression) {
            $this->collectExtraMethodCalls($expression->object, $calls);

            return;
        }

        if ($expression instanceof MethodCallExpression) {
            $calls[] = $expression;

            foreach ($expression->arguments as $argument) {
                $this->collectExtraMethodCalls($argument, $calls);
            }

            return;
        }

        if ($expression instanceof BinaryExpression) {
            $this->collectExtraMethodCalls($expression->left, $calls);
            $this->collectExtraMethodCalls($expression->right, $calls);

            return;
        }

        if ($expression instanceof MatchExpression) {
            $this->collectExtraMethodCalls($expression->subject, $calls);

            foreach ($expression->arms as $arm) {
                $this->collectExtraMethodCalls($arm->result, $calls);
            }
        }
    }

    /**
     * Sampled check for checkContract(Class::class, '__construct'). Constructor
     * arguments are generated under constructor Requires; when the mapping from
     * parameters to fields is known (promoted parameters or explicit mapping)
     * values satisfying the invariant must be accepted and values violating it
     * must be refused with an Exception (a PHP Error always fails). When the
     * mapping is unknown only built objects are checked against the invariant
     * and the output says so.
     *
     * @param  Closure(mixed...): mixed  $method
     * @param  array<array-key, mixed>  $samples
     * @param  list<string>  $assumptions
     */
    private function sampledConstructorCheck(
        MethodContract $contract,
        Closure $method,
        array $samples,
        array $assumptions,
        ?int $seed,
        ?int $inputCount,
    ): ContractEvidence {
        $samples = array_values($samples);
        $totalInputs = $inputCount ?? count($samples);
        $class = $contract->source->className;
        $helper = $this->contractInvariants();
        $invariants = $contract->invariants;

        if ($invariants === [] && class_exists($class)) {
            $invariants = $helper->forClass($class);
        }

        $fieldMap = $helper->constructorFieldMap($class);
        $mappingKnown = $invariants === [];

        if ($invariants !== []) {
            $mappingKnown = $fieldMap['known'];

            if ($mappingKnown) {
                foreach ($fieldMap['fieldToParameter'] as $field => $parameter) {
                    if (! array_key_exists($parameter, $fieldMap['parameterToField'])) {
                        $mappingKnown = false;

                        break;
                    }
                }
            }
        }

        /** @var list<array{invariant: ClassInvariant, expression: Expression}> $rewritten */
        $rewritten = [];

        if ($mappingKnown) {
            foreach ($invariants as $invariant) {
                $known = true;
                $expression = $helper->rewriteThisFieldsToParameters(
                    $invariant->expression,
                    $fieldMap['fieldToParameter'],
                    $known,
                );

                if (! $known) {
                    $mappingKnown = false;

                    break;
                }

                $rewritten[] = ['invariant' => $invariant, 'expression' => $expression];
            }
        }

        $notes = $this->constructorAttributeNotes($contract, null);

        if ($invariants !== [] && ! $mappingKnown) {
            $notes[] = "Parameter-to-field mapping for invariants on {$class} is unknown; only objects that were built were checked against the invariant.";
        }

        if ($samples === []) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::SampledPhpCheck,
                status: VerificationOutcomeStatus::Unsupported,
                contract: $contract,
                assumptions: $assumptions,
                summary: sprintf(
                    'Too few inputs satisfied the constructor preconditions for %s: checked=0 inputs=%d%s; no sample assignments meeting Requires were available for the sampled PHP check. Add inputs or relax Requires. This is a test with sampled evidence, not a proof.',
                    $contract->target(),
                    $totalInputs,
                    $seed !== null ? ' seed=' . $seed : '',
                ),
                failureLocation: $contract->source->span,
                details: [
                    'checkedSamples' => 0,
                    'passedSamples' => 0,
                    'failedSamples' => 0,
                    'skippedSamples' => 0,
                    'discardedSamples' => 0,
                    'inputCount' => $totalInputs,
                    ...($seed !== null ? ['seed' => $seed] : []),
                    ...($notes !== [] ? ['notes' => $notes] : []),
                ],
            );
        }

        $checked = 0;
        $passed = 0;
        $failed = 0;
        $skipped = 0;
        $discarded = 0;
        $constructionDiscarded = 0;
        $refused = 0;
        $discardedEntries = [];
        $attemptedKeys = [];
        $failure = null;
        $firstAssignments = null;
        $sawSatisfyingInvariantInput = false;
        $exhaustiveDomainSize = (new ContractInputGenerator(mappings: $this->mappings))->finiteDomainSize($contract);
        $printableArguments = static fn(array $arguments): array => array_map(
            static fn(mixed $value): string => ContractSampleNormalizer::printable($value),
            $arguments,
        );

        foreach ($samples as $index => $sample) {
            if (! is_array($sample)) {
                throw new InvalidArgumentException("Sample at index {$index} must be an associative array of parameter assignments.");
            }

            $normalized = ContractSampleNormalizer::normalize($contract, $sample, $this->mappings);
            $printableAssignments = ContractSampleNormalizer::printableAssignments($normalized);
            $firstAssignments ??= $printableAssignments;

            if (! $this->clausesHold($contract->requires, $normalized)) {
                $skipped++;

                continue;
            }

            $attemptedKeys[json_encode($printableAssignments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)] = true;
            $runtimeArguments = [];

            try {
                foreach ($contract->parameters as $parameter) {
                    $runtimeArguments[] = $this->runtimeArgument($parameter, $normalized[$parameter->name]);
                }
            } catch (Throwable $exception) {
                if (! $exception instanceof \Exception) {
                    $error = $exception::class . ': ' . $exception->getMessage();
                    $checked++;
                    $failed++;
                    $failure = [
                        'index' => $index,
                        'kind' => 'php_error',
                        'assignments' => $printableAssignments,
                        'error' => $error,
                        'problem' => 'constructor argument construction failed with PHP error: ' . $error,
                        'calls' => [[
                            'kind' => 'construction',
                            'call' => $class . '::__construct',
                            'arguments' => [],
                            'error' => $error,
                        ]],
                    ];

                    break;
                }

                $discarded++;
                $constructionDiscarded++;
                $discardedEntries[] = [
                    'index' => $index,
                    'kind' => 'construction',
                    'assignments' => $printableAssignments,
                    'call' => $class . '::__construct',
                    'error' => $exception::class . ': ' . $exception->getMessage(),
                ];

                continue;
            }

            $predictedSatisfied = true;
            $violatedPrediction = null;

            if ($invariants !== [] && $mappingKnown) {
                foreach ($rewritten as $entry) {
                    try {
                        $prediction = $this->semantics->evaluate($entry['expression'], $normalized);
                    } catch (Throwable $exception) {
                        $error = $exception::class . ': ' . $exception->getMessage();
                        $checked++;
                        $failed++;
                        $failure = [
                            'index' => $index,
                            'kind' => 'invariant',
                            'phase' => 'constructor_prediction',
                            'assignments' => $printableAssignments,
                            'clause' => $entry['invariant']->format(),
                            'clauseLocation' => $entry['invariant']->span->format(),
                            'problem' => 'could not evaluate invariant for constructor arguments: ' . $error,
                            'error' => $error,
                            'calls' => [],
                        ];

                        break 2;
                    }

                    if ($prediction !== true) {
                        $predictedSatisfied = false;
                        $violatedPrediction = $entry['invariant'];

                        break;
                    }
                }

                if ($predictedSatisfied) {
                    $sawSatisfyingInvariantInput = true;
                }
            }

            $callLabel = $class . '::__construct';
            $calls = [[
                'kind' => 'construction',
                'call' => $callLabel,
                'arguments' => $printableArguments(array_map(
                    static fn(ContractParameter $parameter): mixed => $normalized[$parameter->name],
                    $contract->parameters,
                )),
            ]];

            try {
                $observed = $method(...$runtimeArguments);
            } catch (Throwable $exception) {
                if (! $exception instanceof \Exception) {
                    $error = $exception::class . ': ' . $exception->getMessage();
                    $checked++;
                    $failed++;
                    $calls[0]['error'] = $error;
                    $failure = [
                        'index' => $index,
                        'kind' => 'php_error',
                        'assignments' => $printableAssignments,
                        'error' => $error,
                        'problem' => 'constructor threw PHP error: ' . $error,
                        'calls' => $calls,
                    ];

                    break;
                }

                if ($invariants !== [] && $mappingKnown) {
                    if ($predictedSatisfied) {
                        $checked++;
                        $failed++;
                        $error = $exception::class . ': ' . $exception->getMessage();
                        $invariant = $rewritten[0]['invariant'];
                        $calls[0]['error'] = $error;
                        $failure = [
                            'index' => $index,
                            'kind' => 'invariant',
                            'phase' => 'constructor_should_accept',
                            'assignments' => $printableAssignments,
                            'clause' => $invariant->format(),
                            'clauseLocation' => $invariant->span->format(),
                            'problem' => 'constructor refused arguments that satisfy invariant ' . $invariant->format() . ': ' . $error,
                            'error' => $error,
                            'calls' => $calls,
                        ];

                        break;
                    }

                    // Expected refusal of an invariant-violating value.
                    $refused++;
                    $checked++;
                    $passed++;

                    continue;
                }

                if ($invariants !== []) {
                    $discarded++;
                    $constructionDiscarded++;
                    $discardedEntries[] = [
                        'index' => $index,
                        'kind' => 'construction',
                        'assignments' => $printableAssignments,
                        'call' => $callLabel,
                        'error' => $exception::class . ': ' . $exception->getMessage(),
                    ];

                    continue;
                }

                $checked++;
                $failed++;
                $error = $exception::class . ': ' . $exception->getMessage();
                $calls[0]['error'] = $error;
                $failure = [
                    'index' => $index,
                    'kind' => 'php_error',
                    'assignments' => $printableAssignments,
                    'error' => $error,
                    'problem' => 'constructor refused arguments that satisfy Requires: ' . $error,
                    'calls' => $calls,
                ];

                break;
            }

            if (! is_object($observed)) {
                $checked++;
                $failed++;
                $failure = [
                    'index' => $index,
                    'kind' => 'php_error',
                    'assignments' => $printableAssignments,
                    'error' => 'constructor did not return an object',
                    'problem' => 'constructor did not return an object, got ' . get_debug_type($observed),
                    'calls' => $calls,
                ];

                break;
            }

            $resultClass = $contract->result->valueObjectClass ?? $class;

            try {
                $builtModel = $this->runtimeToModelValue(ExpressionType::ValueObject, null, $observed, $resultClass);
            } catch (Throwable $exception) {
                $error = $exception::class . ': ' . $exception->getMessage();
                $checked++;
                $failed++;
                $failure = [
                    'index' => $index,
                    'kind' => 'php_error',
                    'assignments' => $printableAssignments,
                    'error' => $error,
                    'problem' => 'could not read constructed object for invariant/Ensures check: ' . $error,
                    'calls' => $calls,
                ];

                break;
            }

            if (! $builtModel instanceof ValueObjectValue) {
                $checked++;
                $failed++;
                $failure = [
                    'index' => $index,
                    'kind' => 'php_error',
                    'assignments' => $printableAssignments,
                    'error' => 'constructed object did not read as a value object',
                    'problem' => 'could not read constructed object for invariant/Ensures check',
                    'calls' => $calls,
                ];

                break;
            }

            $builtPrintable = ContractSampleNormalizer::printable($builtModel);
            $calls[0]['result'] = $builtPrintable;

            if ($invariants !== [] && $mappingKnown && ! $predictedSatisfied) {
                $checked++;
                $failed++;
                $invariant = $violatedPrediction;
                $failure = [
                    'index' => $index,
                    'kind' => 'invariant',
                    'phase' => 'constructor_should_refuse',
                    'assignments' => $printableAssignments,
                    'result' => $builtPrintable,
                    'clause' => $invariant->format(),
                    'clauseLocation' => $invariant->span->format(),
                    'problem' => 'constructor accepted arguments that violate invariant ' . $invariant->format(),
                    'calls' => $calls,
                ];

                break;
            }

            if ($invariants !== [] || $helper->treeHasInvariants($class)) {
                $violation = $helper->firstViolation($builtModel, 'constructor result');

                if ($violation !== null) {
                    $checked++;
                    $failed++;
                    $invariant = $violation['invariant'];
                    $failure = [
                        'index' => $index,
                        'kind' => 'invariant',
                        'phase' => 'constructor_result',
                        'assignments' => $printableAssignments,
                        'result' => $builtPrintable,
                        'clause' => $invariant->format(),
                        'clauseLocation' => $invariant->span->format(),
                        'problem' => $violation['problem']
                            ?? 'built object violates invariant ' . $invariant->format() . ' on ' . $violation['path'],
                        'calls' => $calls,
                    ];

                    break;
                }
            }

            $ensuresAssignments = [...$normalized, ThisExpression::ASSIGNMENT_KEY => $builtModel];
            $failedClause = null;
            $ensureError = null;

            foreach ($contract->ensures as $clause) {
                try {
                    $value = $this->semantics->evaluate($clause->expression, $ensuresAssignments);
                } catch (Throwable $exception) {
                    $ensureError = $exception;
                    $failedClause = $clause;

                    break;
                }

                if ($value !== true) {
                    $failedClause = $clause;

                    break;
                }
            }

            if ($ensureError !== null) {
                $error = $ensureError::class . ': ' . $ensureError->getMessage();
                $checked++;
                $failed++;
                $failure = [
                    'index' => $index,
                    'kind' => 'php_error',
                    'assignments' => $printableAssignments,
                    'result' => $builtPrintable,
                    'clause' => $failedClause->format(),
                    'clauseLocation' => $failedClause->span->format(),
                    'error' => $error,
                    'problem' => 'could not evaluate constructor Ensures: ' . $error,
                    'calls' => $calls,
                ];

                break;
            }

            if ($failedClause !== null) {
                $checked++;
                $failed++;
                $failure = [
                    'index' => $index,
                    'kind' => 'postcondition',
                    'assignments' => $printableAssignments,
                    'result' => $builtPrintable,
                    'clause' => $failedClause->format(),
                    'clauseLocation' => $failedClause->span->format(),
                    'calls' => $calls,
                ];

                break;
            }

            $checked++;
            $passed++;
        }

        $exhaustive = $exhaustiveDomainSize !== null && count($attemptedKeys) >= $exhaustiveDomainSize;
        $baseDetails = [
            'checkedSamples' => $checked,
            'passedSamples' => $passed,
            'failedSamples' => $failed,
            'skippedSamples' => $skipped,
            'discardedSamples' => $discarded,
            'refusedSamples' => $refused,
            'inputCount' => $totalInputs,
            'minimumCheckedSamples' => self::MINIMUM_CHECKED_SAMPLES,
            'exhaustiveDomain' => $exhaustive,
            'invariantMapping' => [
                'known' => $mappingKnown,
                'note' => ($invariants !== [] && ! $mappingKnown)
                    ? "Parameter-to-field mapping for invariants on {$class} is unknown; only objects that were built were checked against the invariant."
                    : null,
            ],
            ...($seed !== null ? ['seed' => $seed] : []),
        ];

        if ($discardedEntries !== []) {
            $baseDetails['discarded'] = $discardedEntries;
        }

        if ($notes !== []) {
            $baseDetails['notes'] = $notes;
        }

        if ($failure === null && $invariants !== [] && $mappingKnown && ! $sawSatisfyingInvariantInput
            && $seed !== null && count($samples) === $totalInputs) {
            $invariant = $invariants[0];
            $failure = [
                'index' => 0,
                'kind' => 'invariant',
                'phase' => 'constructor_unsatisfiable',
                'assignments' => $firstAssignments,
                'clause' => $invariant->format(),
                'clauseLocation' => $invariant->span->format(),
                'problem' => 'no generated argument values satisfy invariant ' . $invariant->format() . '; an invariant that no value satisfies fails the check',
                'calls' => [],
            ];
            $failed = max(1, $failed);
            $baseDetails['failedSamples'] = $failed;
        }

        if ($failure !== null) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::SampledPhpCheck,
                status: VerificationOutcomeStatus::Refuted,
                contract: $contract,
                assumptions: $assumptions,
                summary: sprintf(
                    'Sampled PHP constructor check refuted the contract for %s on sample index %d (%s): %s; inputs=%d checked=%d passed=%d failed=%d skipped=%d discarded=%d refused=%d%s. This is a test with sampled evidence, not a proof.',
                    $contract->target(),
                    $failure['index'],
                    $failure['kind'],
                    ContractFailureDescription::summary($failure),
                    $totalInputs,
                    $checked,
                    $passed,
                    $failed,
                    $skipped,
                    $discarded,
                    $refused,
                    $seed !== null ? ' seed=' . $seed : '',
                ),
                failureLocation: $contract->source->span,
                experimental: false,
                details: [
                    ...$baseDetails,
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
                summary: sprintf(
                    'Too few inputs satisfied the constructor preconditions for %s: checked=0 skipped=%d discarded=%d inputs=%d%s; no sampled PHP evidence was produced. This is a test with sampled evidence, not a proof.',
                    $contract->target(),
                    $skipped,
                    $discarded,
                    $totalInputs,
                    $seed !== null ? ' seed=' . $seed : '',
                ),
                failureLocation: $contract->source->span,
                experimental: false,
                details: $baseDetails,
            );
        }

        if ($inputCount !== null && ! $exhaustive && $checked < self::MINIMUM_CHECKED_SAMPLES) {
            return new ContractEvidence(
                kind: ContractEvidenceKind::SampledPhpCheck,
                status: VerificationOutcomeStatus::Unsupported,
                contract: $contract,
                assumptions: $assumptions,
                summary: sprintf(
                    'Too few inputs satisfied the constructor preconditions for %s: checked=%d minimum=%d skipped=%d discarded=%d inputs=%d%s; the finite input domain was not exhausted and no sampled PHP evidence was accepted. Add inputs, widen accepted constructor/factory inputs or relax Requires. This is a test with sampled evidence, not a proof.',
                    $contract->target(),
                    $checked,
                    self::MINIMUM_CHECKED_SAMPLES,
                    $skipped,
                    $discarded,
                    $totalInputs,
                    $seed !== null ? ' seed=' . $seed : '',
                ),
                failureLocation: $contract->source->span,
                experimental: false,
                details: $baseDetails,
            );
        }

        return new ContractEvidence(
            kind: ContractEvidenceKind::SampledPhpCheck,
            status: VerificationOutcomeStatus::Unknown,
            contract: $contract,
            assumptions: $assumptions,
            summary: sprintf(
                'Sampled PHP constructor check passed %d/%d samples for %s%s; inputs=%d skipped=%d discarded=%d refused=%d%s; sampled checks are not a universal proof (this is a test, not a proof).',
                $passed,
                $checked,
                $contract->target(),
                $discarded > 0 ? ' with discarded inputs' : '',
                $totalInputs,
                $skipped,
                $discarded,
                $refused,
                $seed !== null ? ' seed=' . $seed : '',
            ),
            experimental: false,
            details: [
                ...$baseDetails,
                'sampledPassed' => true,
            ],
        );
    }

    /**
     * Visible notes for constructor attributes that cannot apply because a
     * mapping factory builds objects without calling the constructor.
     *
     * @return list<string>
     */
    private function constructorAttributeNotes(MethodContract $contract, ?ContractReceiver $receiver): array
    {
        $classes = [];

        if ($receiver !== null && ! $receiver->isEnum) {
            $classes[] = $receiver->class;
        }

        foreach ($contract->parameters as $parameter) {
            if ($parameter->type === ExpressionType::ValueObject && $parameter->valueObjectClass !== null) {
                $classes[] = $parameter->valueObjectClass;
            }
        }

        $expanded = [];
        $queue = $classes;

        while ($queue !== []) {
            $class = array_shift($queue);

            if (in_array($class, $expanded, true)) {
                continue;
            }

            $expanded[] = $class;
            $mapping = ContractValueObjects::mappingFor($class, $this->mappings);

            if ($mapping === null) {
                continue;
            }

            foreach ($mapping->fields as $field) {
                if ($field->type->kind === \Pest\Formal\Domain\MappedTypeKind::ValueObject && $field->type->className !== null) {
                    $queue[] = $field->type->className;
                }
            }
        }

        $notes = [];

        foreach ($expanded as $class) {
            if (! class_exists($class) || enum_exists($class)) {
                continue;
            }

            $mapping = ContractValueObjects::mappingFor($class, $this->mappings);

            if ($mapping === null || ! $mapping->hasFactory()) {
                continue;
            }

            $constructor = (new \ReflectionClass($class))->getConstructor();

            if ($constructor === null) {
                continue;
            }

            $hasConstructorContract = false;

            foreach ($constructor->getAttributes() as $attribute) {
                $name = ltrim($attribute->getName(), '\\');

                if (strcasecmp($name, \Pest\Formal\Contract\Requires::class) === 0
                    || strcasecmp($name, \Pest\Formal\Contract\Ensures::class) === 0) {
                    $hasConstructorContract = true;

                    break;
                }
            }

            if ($hasConstructorContract) {
                $notes[] = "Constructor attributes (Requires/Ensures) on {$class} were not applied: objects of {$class} are built by a mapping factory, not through the constructor; class invariants are still checked on built objects.";
            }
        }

        return array_values(array_unique($notes));
    }

}
