<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use Closure;
use InvalidArgumentException;
use Pest\Formal\Stateful\HistoryFailure;

/**
 * Shrinks a failing refund history by deleting commands while preserving
 * command dependencies and the observed failure signature. Commands stay
 * keyed by stable identifiers so the minimized history is reproducible from
 * disk.
  * @api
  */
final class RefundHistoryShrinker
{
    /**
     * @param  Closure(RefundHistory): ?HistoryFailure  $failureDetector
     */
    public function shrink(
        RefundHistory $history,
        Closure $failureDetector,
        int $maxAttempts = 500,
        ?string $preserveSignature = null,
    ): HistoryShrinkingResult {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('Shrinking maxAttempts must be at least 1.');
        }

        $initialFailure = $failureDetector($history);

        if ($initialFailure === null) {
            throw new InvalidArgumentException('History does not reproduce a failure.');
        }

        $signature = $preserveSignature ?? $initialFailure->signature;
        $current = $history;
        $attempts = 0;
        $budgetExhausted = false;
        $changed = true;

        while ($changed && ! $budgetExhausted) {
            $changed = false;
            $count = count($current->commands);

            for ($index = $count - 1; $index >= 0; $index--) {
                if ($attempts >= $maxAttempts) {
                    $budgetExhausted = true;

                    break 2;
                }

                $candidateCommands = $current->commands;
                array_splice($candidateCommands, $index, 1);

                if (! $this->dependenciesSatisfied($candidateCommands)) {
                    continue;
                }

                try {
                    $candidate = $current->withCommands($candidateCommands);
                } catch (InvalidArgumentException) {
                    continue;
                }

                $attempts++;
                $failure = $failureDetector($candidate);

                if ($failure !== null && $failure->signature === $signature) {
                    $current = $candidate;
                    $changed = true;

                    break;
                }
            }
        }

        $finalFailure = $failureDetector($current) ?? $initialFailure;

        return new HistoryShrinkingResult(
            original: $history,
            minimized: $current,
            failure: $finalFailure,
            attempts: $attempts,
            budgetExhausted: $budgetExhausted,
        );
    }

    /**
     * @param  list<\Pest\Formal\Stateful\HistoryCommand>  $commands
     */
    private function dependenciesSatisfied(array $commands): bool
    {
        $present = [];

        foreach ($commands as $command) {
            foreach ($command->dependsOn as $dependency) {
                if (! isset($present[$dependency])) {
                    return false;
                }
            }

            $present[$command->key] = true;
        }

        return true;
    }
}
