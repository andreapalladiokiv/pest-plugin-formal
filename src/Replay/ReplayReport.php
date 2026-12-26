<?php

declare(strict_types=1);

namespace Pest\Formal\Replay;

use Pest\Formal\Semantics\SemanticReplay;

/**
 * @api
 */
final readonly class ReplayReport
{
    /**
     * @param  array<string, int|bool|string>  $assignments
     */
    public function __construct(
        public ReplayClassification $classification,
        public array $assignments,
        public SemanticReplay $modelReplay,
        public ?bool $phpValue = null,
        public ?string $phpError = null,
        public string $message = '',
    ) {}

    public function isConfirmedRefutation(): bool
    {
        return $this->classification === ReplayClassification::ModelViolation;
    }

    public function isModelFailure(): bool
    {
        return $this->classification === ReplayClassification::ModelFailure;
    }

    public function isPhpFailure(): bool
    {
        return $this->classification === ReplayClassification::PhpFailure;
    }

    public function isPhpDivergence(): bool
    {
        return $this->classification === ReplayClassification::PhpDivergence;
    }

    public function describe(): string
    {
        $lines = [
            'Classification: ' . $this->classification->value,
            'Model replay: ' . $this->modelReplay->describe(),
            'Assignments: ' . json_encode($this->assignments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ];

        if ($this->phpValue !== null) {
            $lines[] = 'PHP predicate: ' . ($this->phpValue ? 'true' : 'false');
        }

        if ($this->phpError !== null) {
            $lines[] = 'PHP failure: ' . $this->phpError;
        }

        if ($this->message !== '') {
            $lines[] = 'Message: ' . $this->message;
        }

        return implode("\n", $lines);
    }
}
