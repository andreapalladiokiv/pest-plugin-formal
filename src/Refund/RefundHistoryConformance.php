<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use Pest\Formal\Conformance\RefundImplementation;
use Pest\Formal\Expression\BigInteger;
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
                $expectedKind = $expectedStep !== null ? $expectedStep->kind : StepKind::DeclinedDuplicate;
                $expectedState = $expectedStep !== null ? $expectedStep->state : $initial;
                $error = $exception::class.': '.$exception->getMessage();

                $signature = "conformance:exception:{$expectedKind->value}";

                return new HistoryFailure(
                    signature: $signature,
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
                    fingerprint: self::fingerprint([
                        'kind' => 'exception',
                        'signature' => $signature,
                        'expectedKind' => $expectedKind->value,
                        'requestId' => $step->request->id,
                        'requestAmount' => $step->request->amount,
                        'outcome' => $step->outcome->value,
                        'errorClass' => $exception::class,
                        'errorMessage' => $exception->getMessage(),
                    ]),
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
                $stateDelta = self::stateDelta($expectedStep->state, $observedStep->state);

                return new HistoryFailure(
                    signature: $signature,
                    message: "expected kind={$expectedStep->kind->value}, refunded={$expectedStep->state->refunded}; observed kind={$observedStep->kind->value}, refunded={$observedStep->state->refunded}",
                    step: $index,
                    details: [
                        'expectedKind' => $expectedStep->kind->value,
                        'observedKind' => $observedStep->kind->value,
                        'expectedState' => $expectedStep->state->toArray(),
                        'observedState' => $observedStep->state->toArray(),
                        'request' => $expectedStep->request->toArray(),
                        'outcome' => $expectedStep->outcome->value,
                        'stateDelta' => $stateDelta,
                    ],
                    fingerprint: self::fingerprint([
                        'kind' => 'step',
                        'signature' => $signature,
                        'expectedKind' => $expectedStep->kind->value,
                        'observedKind' => $observedStep->kind->value,
                        'mismatch' => $observedStep->kind !== $expectedStep->kind ? 'kind' : 'state',
                        'requestId' => $expectedStep->request->id,
                        'requestAmount' => $expectedStep->request->amount,
                        'outcome' => $expectedStep->outcome->value,
                        'stateDelta' => $stateDelta,
                    ]),
                );
            }
        }

        if (! $observedState->equals($expected->finalState)) {
            $signature = 'conformance:final_state';
            $stateDelta = self::stateDelta($expected->finalState, $observedState);

            return new HistoryFailure(
                signature: $signature,
                message: 'final state disagrees with the canonical model event path',
                details: [
                    'expectedState' => $expected->finalState->toArray(),
                    'observedState' => $observedState->toArray(),
                    'stateDelta' => $stateDelta,
                ],
                fingerprint: self::fingerprint([
                    'kind' => 'final_state',
                    'signature' => $signature,
                    'stateDelta' => $stateDelta,
                ]),
            );
        }

        return null;
    }

    /**
     * @return array{captured: string, refunded: string, processed: int, declined: int}
     */
    private static function stateDelta(RefundState $expected, RefundState $observed): array
    {
        return [
            'captured' => BigInteger::fromInt($observed->captured)
                ->subtract(BigInteger::fromInt($expected->captured))->toDecimal(),
            'refunded' => BigInteger::fromInt($observed->refunded)
                ->subtract(BigInteger::fromInt($expected->refunded))->toDecimal(),
            'processed' => count($observed->processed) - count($expected->processed),
            'declined' => count($observed->declined) - count($expected->declined),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function fingerprint(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
