<?php

declare(strict_types=1);

namespace Pest\Formal\SelfVerification;

/**
 * Compares actual PHP translation, semantics replay and reporting behavior
 * with samples emitted by the Lean self-verification model. Counts are sampled
 * conformance and are never merged with Lean theorem proof verdicts.
  * @api
 */
final class SelfVerificationConformanceRunner
{
    public function run(
        SelfVerificationFixture $fixture,
        SelfVerificationImplementation $implementation,
    ): SelfVerificationConformanceReport {
        $failures = [];
        $matchedTranslations = 0;
        $assignmentSamples = 0;
        $matchedAssignments = 0;
        $matchedReports = 0;

        foreach ($fixture->translationSamples as $sample) {
            $observedProposition = $implementation->translate($sample);

            if ($observedProposition === $sample->expectedProposition) {
                $matchedTranslations++;
            } else {
                $failures[] = new SelfVerificationConformanceFailure(
                    kind: 'translation',
                    sample: $sample->name,
                    expected: $sample->expectedProposition,
                    observed: $observedProposition,
                    message: 'Actual PHP obligation translator output differs from the Lean translation model.',
                );
            }

            foreach ($sample->assignments as $assignment) {
                $assignmentSamples++;
                $observed = $implementation->evaluate($sample, $assignment);
                $expectedObligation = ! $assignment->assumption || $assignment->conclusion;

                if ($observed['assumption'] === $assignment->assumption
                    && $observed['conclusion'] === $assignment->conclusion
                    && $expectedObligation === $assignment->obligation) {
                    $matchedAssignments++;

                    continue;
                }

                $failures[] = new SelfVerificationConformanceFailure(
                    kind: 'evaluation',
                    sample: "{$sample->name}/{$assignment->name}",
                    expected: sprintf(
                        'assumption=%s conclusion=%s obligation=%s',
                        $assignment->assumption ? 'true' : 'false',
                        $assignment->conclusion ? 'true' : 'false',
                        $assignment->obligation ? 'true' : 'false',
                    ),
                    observed: sprintf(
                        'assumption=%s conclusion=%s obligation=%s',
                        $observed['assumption'] ? 'true' : 'false',
                        $observed['conclusion'] ? 'true' : 'false',
                        $expectedObligation ? 'true' : 'false',
                    ),
                    message: 'Actual PHP declared-semantics replay differs from the Lean reference semantics.',
                );
            }
        }

        foreach ($fixture->reportingSamples as $sample) {
            $observedStatus = $implementation->report($sample);

            if ($observedStatus === $sample->expectedStatus) {
                $matchedReports++;

                continue;
            }

            $failures[] = new SelfVerificationConformanceFailure(
                kind: 'reporting',
                sample: $sample->name,
                expected: $sample->expectedStatus,
                observed: $observedStatus,
                message: 'Actual PHP reporter/verifier outcome differs from the Lean reporting policy model.',
            );
        }

        return new SelfVerificationConformanceReport(
            translationSamples: count($fixture->translationSamples),
            matchedTranslations: $matchedTranslations,
            assignmentSamples: $assignmentSamples,
            matchedAssignments: $matchedAssignments,
            reportingSamples: count($fixture->reportingSamples),
            matchedReports: $matchedReports,
            failures: $failures,
        );
    }
}
