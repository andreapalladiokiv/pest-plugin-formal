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
    ) {}

    public function describe(): string
    {
        $prefix = $this->step === null ? '' : "Step {$this->step}: ";

        return "{$prefix}{$this->message}";
    }
}
