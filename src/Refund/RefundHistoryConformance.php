<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use Pest\Formal\Conformance\RefundImplementation;
use Pest\Formal\Stateful\HistoryFailure;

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
        $steps = $history->steps();
        $expected = $this->replayer->live($history->initialState(), $steps);
        $observed = $this->replayer->execute($history->initialState(), $steps, $implementation);

        foreach ($expected->steps as $index => $expectedStep) {
            $observedStep = $observed->steps[$index] ?? null;

            if ($observedStep === null
                || $observedStep->kind !== $expectedStep->kind
                || ! $observedStep->state->equals($expectedStep->state)) {
                $observedStep ??= new RefundPathStep(
                    $index,
                    $expectedStep->request,
                    $expectedStep->outcome,
                    StepKind::DeclinedDuplicate,
                    $observed->finalState,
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

        if (! $observed->finalState->equals($expected->finalState)) {
            $signature = 'conformance:final_state';

            return new HistoryFailure(
                signature: $signature,
                message: 'final state disagrees with the canonical model event path',
                details: [
                    'expectedState' => $expected->finalState->toArray(),
                    'observedState' => $observed->finalState->toArray(),
                ],
            );
        }

        return null;
    }
}
