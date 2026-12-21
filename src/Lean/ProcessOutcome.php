<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

/**
 * @api
 */
final readonly class ProcessOutcome
{
    /**
     * @param  array<string, string|false>  $environment
     */
    public function __construct(
        public bool $started,
        public bool $timedOut,
        public ?int $exitCode,
        public string $stdout,
        public string $stderr,
        public ?string $error = null,
    ) {}

    public function successful(): bool
    {
        return $this->started && ! $this->timedOut && $this->exitCode === 0;
    }

    public function combinedOutput(): string
    {
        return trim(implode("\n", array_filter([$this->stdout, $this->stderr], static fn (string $part): bool => $part !== '')));
    }
}
