<?php

declare(strict_types=1);

namespace Pest\Formal\SelfVerification;

/**
 * PHP implementation compared by the self-verification conformance runner.
 * Implementations are sampled on concrete expressions, assignments and
 * reporting inputs; passing samples is never a universally quantified proof.
  * @api
 */
interface SelfVerificationImplementation
{
    public function translate(SelfVerificationTranslationSample $sample): string;

    /**
     * @return array{assumption: bool, conclusion: bool}
     */
    public function evaluate(SelfVerificationTranslationSample $sample, SelfVerificationAssignment $assignment): array;

    public function report(SelfVerificationReportingSample $sample): string;
}
