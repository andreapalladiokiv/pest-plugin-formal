<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

/**
 * @api
 */
final readonly class HistoryFailure
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public string $signature,
        public string $message,
        public ?int $step = null,
        public array $details = [],
        public ?string $fingerprint = null,
    ) {}

    /**
     * Richer failure identity used to prevent shrinking from silently
     * changing the failure while keeping the same coarse signature.
     */
    public function identity(): string
    {
        return $this->fingerprint ?? $this->signature;
    }

    public function describe(): string
    {
        $prefix = $this->step === null ? '' : "Step {$this->step}: ";

        return "{$prefix}{$this->message}";
    }
}
