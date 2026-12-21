<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use Pest\Formal\Stateful\HistoryFailure;

/**
 * @api
 */
final readonly class HistoryShrinkingResult
{
    public function __construct(
        public RefundHistory $original,
        public RefundHistory $minimized,
        public HistoryFailure $failure,
        public int $attempts,
        public bool $budgetExhausted,
    ) {}

    public function removedCount(): int
    {
        return count($this->original->commands) - count($this->minimized->commands);
    }

    public function saveTo(string $path): void
    {
        $this->minimized->writeFile($path);
    }

    public function describe(): string
    {
        return sprintf(
            'Shrunk history %d -> %d command(s) in %d attempt(s), preserved failure [%s] at step %s%s',
            count($this->original->commands),
            count($this->minimized->commands),
            $this->attempts,
            $this->failure->signature,
            $this->failure->step === null ? '<final>' : (string) $this->failure->step,
            $this->budgetExhausted ? ' (budget exhausted)' : '',
        );
    }
}
