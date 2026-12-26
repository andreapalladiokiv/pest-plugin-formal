<?php

declare(strict_types=1);

namespace Pest\Formal\Counterexample;

use Pest\Formal\Replay\ReplayReport;
use Pest\Formal\Witness\PropertyIdentity;
use Pest\Formal\Witness\Witness;
use Pest\Formal\Witness\WitnessDisplay;

/**
 * @api
 */
final readonly class CounterexampleReplayResult
{
    public function __construct(
        public CounterexampleReplayStatus $status,
        public PropertyIdentity $property,
        public Witness $originalWitness,
        public Witness $minimizedWitness,
        public string $replayCommand,
        public ?ReplayReport $replayReport = null,
        public ?MinimizationResult $minimization = null,
        public string $message = '',
    ) {}

    public function isRefuted(): bool
    {
        return $this->status === CounterexampleReplayStatus::Refuted;
    }

    public function isPhpDivergence(): bool
    {
        return $this->status === CounterexampleReplayStatus::PhpDivergence;
    }

    public function isPhpFailure(): bool
    {
        return $this->status === CounterexampleReplayStatus::PhpFailure;
    }

    public function isStale(): bool
    {
        return $this->status === CounterexampleReplayStatus::StaleWitness;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'property' => $this->property->toArray(),
            'witness' => $this->minimizedWitness->toArray(),
            'replayCommand' => $this->replayCommand,
            'replay' => $this->replayReport?->describe(),
            'minimization' => $this->minimization === null ? null : [
                'attempts' => $this->minimization->attempts,
                'maxAttempts' => $this->minimization->maxAttempts,
                'improved' => $this->minimization->improved,
                'budgetExhausted' => $this->minimization->budgetExhausted,
                'original' => WitnessDisplay::values($this->minimization->originalValues),
                'minimized' => WitnessDisplay::values($this->minimization->minimizedValues),
            ],
            'message' => $this->message,
        ];
    }

    public function describe(): string
    {
        $lines = [
            'Status: ' . $this->status->value,
            "Property: {$this->property->name} ({$this->property->fingerprint})",
            'Witness: ' . json_encode(WitnessDisplay::values($this->originalWitness->values()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'Minimized: ' . json_encode(WitnessDisplay::values($this->minimizedWitness->values()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ];

        if ($this->minimization !== null) {
            $lines[] = 'Minimization: ' . $this->minimization->describe();
        }

        if ($this->replayReport !== null) {
            $lines[] = 'Model replay: ' . $this->replayReport->modelReplay->describe();

            if ($this->replayReport->phpError !== null) {
                $lines[] = 'PHP failure: ' . $this->replayReport->phpError;
            } elseif ($this->replayReport->phpValue !== null) {
                $lines[] = 'PHP predicate: ' . ($this->replayReport->phpValue ? 'true' : 'false');
            }

            $lines[] = 'Replay classification: ' . $this->replayReport->classification->value;
        }

        if ($this->message !== '') {
            $lines[] = 'Message: ' . $this->message;
        }

        $lines[] = 'Replay: ' . $this->replayCommand;

        return implode("\n", $lines);
    }
}
