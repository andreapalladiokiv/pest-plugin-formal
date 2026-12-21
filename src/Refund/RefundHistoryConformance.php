<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use Pest\Formal\Conformance\RefundImplementation;
use Pest\Formal\Stateful\HistoryFailure;
use Throwable;

/**
 * Detects the first divergence between the canonical model event path and an
 * independent PHP implementation for a replayable history.
  * @api
  */
final class RefundHistoryConformance
{
    public function __construct(
        private readonly RefundReplayer $replayer = new RefundReplayer,
    ) {}

    public function detect(RefundHistory $history, RefundImplementation $implementation): ?HistoryFailure
    {
        $initial = $history->initialState();
        $steps = $history->steps();
        $expected = $this->replayer->live($initial, $steps);
        $observedState = $initial;
        $observedSteps = [];

        foreach ($steps as $index => $step) {
            try {
                $execution = $implementation->submit($observedState, $step->request, $step->outcome);
            } catch (Throwable $exception) {
                $expectedStep = $expected->steps[$index] ?? null;
                $expectedKind = $expectedStep?->kind ?? StepKind::DeclinedDuplicate;
                $expectedState = $expectedStep?->state ?? $initial;
                $error = $exception::class.': '.$exception->getMessage();

                return new HistoryFailure(
                    signature: "conformance:exception:{$expectedKind->value}",
                    message: sprintf(
                        'step %d: expected kind=%s, refunded=%d; implementation threw %s',
                        $index,
                        $expectedKind->value,
                        $expectedState->refunded,
                        $error,
                    ),
                    step: $index,
                    details: [
                        'expectedKind' => $expectedKind->value,
                        'expectedState' => $expectedState->toArray(),
                        'observedError' => $error,
                        'request' => $step->request->toArray(),
                        'outcome' => $step->outcome->value,
                    ],
                );
            }

            $observedState = $execution->state;
            $observedSteps[$index] = new RefundPathStep(
                $index,
                $step->request,
                $step->outcome,
                $execution->kind,
                $execution->state,
            );
        }

        foreach ($expected->steps as $index => $expectedStep) {
            $observedStep = $observedSteps[$index] ?? null;

            if ($observedStep === null
                || $observedStep->kind !== $expectedStep->kind
                || ! $observedStep->state->equals($expectedStep->state)) {
                $observedStep ??= new RefundPathStep(
                    $index,
                    $expectedStep->request,
                    $expectedStep->outcome,
                    StepKind::DeclinedDuplicate,
                    $observedState,
                );
                $signature = "conformance:{$expectedStep->kind->value}->{$observedStep->kind->value}";

                return new HistoryFailure(
                    signature: $signature,
                    message: "expected kind={$expectedStep->kind->value}, refunded={$expectedStep->state->refunded}; observed kind={$observedStep->kind->value}, refunded={$observedStep->state->refunded}",
                    step: $index,
                    details: [
                        'expectedKind' => $expectedStep->kind->value,
                        'observedKind' => $observedStep->kind->value,
                        'expectedState' => $expectedStep->state->toArray(),
                        'observedState' => $observedStep->state->toArray(),
                    ],
                );
            }
        }

        if (! $observedState->equals($expected->finalState)) {
            $signature = 'conformance:final_state';

            return new HistoryFailure(
                signature: $signature,
                message: 'final state disagrees with the canonical model event path',
                details: [
                    'expectedState' => $expected->finalState->toArray(),
                    'observedState' => $observedState->toArray(),
                ],
            );
        }

        return null;
    }
}
