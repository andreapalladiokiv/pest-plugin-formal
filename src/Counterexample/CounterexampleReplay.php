<?php

declare(strict_types=1);

namespace Pest\Formal\Counterexample;

use Closure;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Replay\PhpReplay;
use Pest\Formal\Replay\ReplayClassification;
use Pest\Formal\Semantics\DeclaredSemantics;
use Pest\Formal\Semantics\SemanticReplay;
use Pest\Formal\Witness\InvalidWitnessException;
use Pest\Formal\Witness\PropertyIdentity;
use Pest\Formal\Witness\StaleWitnessException;
use Pest\Formal\Witness\Witness;

/**
 * End-to-end counterexample replay: independently validate freshness and the
 * declared-semantics violation first, classify optional PHP replay, minimize
 * within a fixed budget while preserving the classification, and attach a
 * reproducible replay command.
  * @api
  */
final readonly class CounterexampleReplay
{
    public function __construct(
        private DeclaredSemantics $semantics = new DeclaredSemantics(),
        private WitnessMinimizer $minimizer = new WitnessMinimizer(),
    ) {}

    /**
     * @param  (Closure(mixed...): mixed)|null  $phpPredicate
     */
    public function replay(
        PropertySpecification $property,
        Witness $witness,
        ?Closure $phpPredicate = null,
        ?MinimizationBudget $budget = null,
        ?string $replayCommand = null,
        bool $minimize = true,
    ): CounterexampleReplayResult {
        $identity = PropertyIdentity::fromSpecification($property);
        $replayCommand ??= sprintf('%s bin/pest-formal replay', escapeshellarg(PHP_BINARY));

        try {
            $witness->assertMatches($property);
        } catch (StaleWitnessException $exception) {
            return new CounterexampleReplayResult(
                CounterexampleReplayStatus::StaleWitness,
                $identity,
                $witness,
                $witness,
                $replayCommand,
                message: $exception->getMessage(),
            );
        } catch (InvalidWitnessException $exception) {
            return new CounterexampleReplayResult(
                CounterexampleReplayStatus::InvalidWitness,
                $identity,
                $witness,
                $witness,
                $replayCommand,
                message: $exception->getMessage(),
            );
        }

        $phpReplay = new PhpReplay($this->semantics);
        $report = $phpReplay->replay($property, $witness->values(), $phpPredicate);

        $status = match ($report->classification) {
            ReplayClassification::ModelViolation => CounterexampleReplayStatus::Refuted,
            ReplayClassification::PhpDivergence => CounterexampleReplayStatus::PhpDivergence,
            ReplayClassification::PhpFailure => CounterexampleReplayStatus::PhpFailure,
            ReplayClassification::ModelFailure => CounterexampleReplayStatus::ModelFailure,
        };

        if ($status === CounterexampleReplayStatus::ModelFailure) {
            return new CounterexampleReplayResult(
                $status,
                $identity,
                $witness,
                $witness,
                $replayCommand,
                $report,
                message: $report->message,
            );
        }

        $minimization = null;
        $minimized = $witness;

        if ($minimize) {
            $preserve = null;

            if ($phpPredicate !== null) {
                $classification = $report->classification;
                $semantics = $this->semantics;
                $preserve = static function (array $assignments, SemanticReplay $replay) use ($semantics, $property, $phpPredicate, $classification): bool {
                    return (new PhpReplay($semantics))->replay($property, $assignments, $phpPredicate)->classification === $classification;
                };
            }

            try {
                $minimization = $this->minimizer->minimize(
                    $property,
                    $witness,
                    $budget ?? new MinimizationBudget(),
                    $preserve,
                );
                $minimized = $minimization->minimized;
            } catch (InvalidWitnessException $exception) {
                return new CounterexampleReplayResult(
                    CounterexampleReplayStatus::InvalidWitness,
                    $identity,
                    $witness,
                    $witness,
                    $replayCommand,
                    $report,
                    message: $exception->getMessage(),
                );
            }
        }

        return new CounterexampleReplayResult(
            status: $status,
            property: $identity,
            originalWitness: $witness,
            minimizedWitness: $minimized,
            replayCommand: $replayCommand,
            replayReport: $report,
            minimization: $minimization,
            message: $report->message,
        );
    }
}
