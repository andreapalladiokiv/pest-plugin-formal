<?php

declare(strict_types=1);

namespace Pest\Formal\Conformance;

use JsonException;
use Pest\Formal\Refund\Outcome;
use Pest\Formal\Refund\RefundRequest;
use Pest\Formal\Refund\RefundState;
use Pest\Formal\Refund\StepKind;

/**
 * @api
 */
final readonly class ConformanceFailure
{
    public function __construct(
        public int $seed,
        public string $scenario,
        public int $step,
        public RefundRequest $request,
        public Outcome $outcome,
        public StepKind $expectedKind,
        public RefundState $expectedState,
        public ?StepKind $observedKind,
        public ?RefundState $observedState,
        public string $replayCommand,
        public ?string $observedError = null,
    ) {}

    public function describe(): string
    {
        return implode("\n", [
            'Conformance failure',
            "Seed: {$this->seed}",
            "Scenario: {$this->scenario}",
            "Step: {$this->step}",
            "Request: id={$this->request->id}, amount={$this->request->amount}, outcome={$this->outcome->value}",
            "Expected: kind={$this->expectedKind->value}, state={$this->stateJson($this->expectedState)}",
            $this->observedKind !== null && $this->observedState !== null
                ? "Observed: kind={$this->observedKind->value}, state={$this->stateJson($this->observedState)}"
                : 'Observed: error=' . ($this->observedError ?? 'no execution result'),
            "Replay: {$this->replayCommand}",
        ]);
    }

    private function stateJson(RefundState $state): string
    {
        try {
            return json_encode($state->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            return '{"captured":"' . $state->captured . '","refunded":"' . $state->refunded . '"}';
        }
    }
}
