<?php

declare(strict_types=1);

namespace Pest\Formal\Counterexample;

use InvalidArgumentException;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Smt\SmtSearchResult;
use Pest\Formal\Smt\SmtStatus;
use Pest\Formal\Smt\Z3Solver;
use Pest\Formal\Source\PhpTargetPlatform;
use Pest\Formal\Verification\VerificationOutcome;
use Pest\Formal\Witness\ReproducibilityMetadata;
use Pest\Formal\Witness\Witness;

/**
 * Optional Z3-backed counterexample search, approved in ADR 0002.
 *
 * It is explicit opt-in: callers must instantiate this adapter or `Z3Solver`.
 * UNSAT, timeouts, unavailable solvers and failed model replays never become
 * proof or refutation outcomes.
 */
final readonly class Z3CounterexampleSearch
{
    public const string GENERATOR = 'z3-smt-v1';

    public function __construct(
        private Z3Solver $solver = new Z3Solver(),
    ) {}

    public function search(PropertySpecification $property, ?float $timeoutSeconds = null): SearchResult
    {
        $result = $this->solver->search($property, $timeoutSeconds);
        $generator = self::GENERATOR;

        return match ($result->status) {
            SmtStatus::Sat => $this->refuted($property, $result, $timeoutSeconds),
            SmtStatus::Unsat => new SearchResult(
                outcome: VerificationOutcome::unknown(
                    $property,
                    'Z3 reported no violating assignment (unsat); this is search evidence in the supported fragment and never a proof.',
                    ['smtStatus' => $result->status->value],
                ),
                generator: $generator,
                stopReason: 'no_counterexample',
                solverVersion: $result->solverVersion,
            ),
            SmtStatus::Contradictory => new SearchResult(
                outcome: VerificationOutcome::invalidSpecification(
                    $property,
                    'Z3 reported that the assumptions are contradictory.',
                    ['smtStatus' => $result->status->value],
                ),
                generator: $generator,
                stopReason: 'contradictory',
                solverVersion: $result->solverVersion,
            ),
            SmtStatus::Timeout => new SearchResult(
                outcome: VerificationOutcome::timeout(
                    $property,
                    $result->message ?? 'Z3 timed out.',
                    ['smtStatus' => $result->status->value],
                ),
                generator: $generator,
                stopReason: 'timeout',
                solverVersion: $result->solverVersion,
            ),
            SmtStatus::Unavailable => new SearchResult(
                outcome: VerificationOutcome::unsupported(
                    $property,
                    $result->message ?? 'Z3 is unavailable.',
                    ['smtStatus' => $result->status->value],
                ),
                generator: $generator,
                stopReason: 'unavailable',
                solverVersion: $result->solverVersion,
            ),
            SmtStatus::InvalidSpecification => new SearchResult(
                outcome: VerificationOutcome::invalidSpecification(
                    $property,
                    $result->message ?? 'Invalid specification for Z3.',
                    ['smtStatus' => $result->status->value],
                ),
                generator: $generator,
                stopReason: 'invalid_specification',
                solverVersion: $result->solverVersion,
            ),
            SmtStatus::ModelFailure => new SearchResult(
                outcome: VerificationOutcome::unknown(
                    $property,
                    $result->message ?? 'Z3 model failed replay against the declared semantics.',
                    ['smtStatus' => $result->status->value, 'assignments' => $result->assignments],
                ),
                generator: $generator,
                stopReason: 'model_failure',
                solverVersion: $result->solverVersion,
            ),
            SmtStatus::Unknown => new SearchResult(
                outcome: VerificationOutcome::unknown(
                    $property,
                    $result->message ?? 'Z3 returned unknown.',
                    ['smtStatus' => $result->status->value],
                ),
                generator: $generator,
                stopReason: 'unknown',
                solverVersion: $result->solverVersion,
            ),
        };
    }

    private function refuted(PropertySpecification $property, SmtSearchResult $result, ?float $timeoutSeconds): SearchResult
    {
        try {
            $witness = Witness::forProperty(
                $property,
                $result->assignments,
                new ReproducibilityMetadata(
                    generator: self::GENERATOR,
                    targetPlatform: PhpTargetPlatform::TARGET,
                    solverVersion: $result->solverVersion,
                    seed: null,
                    options: $timeoutSeconds !== null ? ['timeoutSeconds' => (string) $timeoutSeconds] : [],
                ),
            );
            $outcome = VerificationOutcome::refuted(
                $property,
                $witness,
                $result->message ?? 'Z3 candidate replayed as a violation of the declared semantics.',
                ['smtStatus' => $result->status->value],
            );
        } catch (InvalidArgumentException $exception) {
            return new SearchResult(
                outcome: VerificationOutcome::unknown(
                    $property,
                    'Z3 candidate could not be converted into a replayable witness: ' . $exception->getMessage(),
                    ['smtStatus' => $result->status->value],
                ),
                generator: self::GENERATOR,
                stopReason: 'model_failure',
                solverVersion: $result->solverVersion,
            );
        }

        return new SearchResult(
            outcome: $outcome,
            generator: self::GENERATOR,
            stopReason: 'violation',
            solverVersion: $result->solverVersion,
        );
    }
}
