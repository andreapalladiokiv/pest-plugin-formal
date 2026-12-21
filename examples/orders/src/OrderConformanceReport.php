<?php

declare(strict_types=1);

namespace Example\Orders;

final readonly class OrderConformanceReport
{
    /**
     * @param  list<array{scenario: string, step: int, action: string, expectedEvent: string, observedEvent: string, expectedState: array<string, mixed>, observedState: array<string, mixed>}>  $failures
     */
    public function __construct(
        public int $scenarioCount,
        public int $stepCount,
        public int $passedSteps,
        public array $failures,
        public string $replayCommand,
    ) {}

    public function isSuccessful(): bool
    {
        return $this->failures === [];
    }

    public function summary(): string
    {
        return sprintf(
            'Order conformance: %d/%d scenarios, %d/%d steps passed, %d failure(s)',
            count($this->failures) === 0 ? $this->scenarioCount : max(0, $this->scenarioCount - 1),
            $this->scenarioCount,
            $this->passedSteps,
            $this->stepCount,
            count($this->failures),
        );
    }

    public function describe(): string
    {
        if ($this->failures === []) {
            return $this->summary();
        }

        $failure = $this->failures[0];

        return implode("\n", [
            $this->summary(),
            "Scenario: {$failure['scenario']}",
            "Step: {$failure['step']}",
            "Action: {$failure['action']}",
            "Expected: event={$failure['expectedEvent']}, state=".json_encode($failure['expectedState'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            "Observed: event={$failure['observedEvent']}, state=".json_encode($failure['observedState'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'Replay: '.$this->replayCommand,
        ]);
    }
}
