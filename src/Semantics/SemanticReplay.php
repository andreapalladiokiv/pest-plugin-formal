<?php

declare(strict_types=1);

namespace Pest\Formal\Semantics;

/**
 * @api
 */
final readonly class SemanticReplay
{
    public function __construct(
        public bool $assumptionSatisfied = false,
        public bool $conclusionSatisfied = false,
        public ?string $error = null,
    ) {}

    public static function failed(string $error): self
    {
        return new self(error: $error);
    }

    public function isModelViolation(): bool
    {
        return $this->error === null && $this->assumptionSatisfied && ! $this->conclusionSatisfied;
    }

    public function holds(): bool
    {
        return $this->error === null && ! $this->isModelViolation();
    }

    public function describe(): string
    {
        if ($this->error !== null) {
            return "Replay rejected: {$this->error}";
        }

        return sprintf(
            'assumption=%s conclusion=%s%s',
            $this->assumptionSatisfied ? 'true' : 'false',
            $this->conclusionSatisfied ? 'true' : 'false',
            $this->isModelViolation() ? ' (model violation)' : '',
        );
    }
}
