<?php

declare(strict_types=1);

namespace PestFormalFixture\Refund;

use InvalidArgumentException;

/**
 * Independent PHP example implementation of the refund rules. It intentionally
 * does not use the Lean model or its expected states.
 *
 * @phpstan-type Request array{id:int, amount:int}
 * @phpstan-type State array{captured:int, refunded:int, processed:list<Request>, declined:list<Request>}
 */
class RefundService
{
    /**
     * @param  State  $state
     * @return array{kind:string, state:State}
     */
    public function submit(array $state, int $id, int $amount, string $outcome): array
    {
        $request = ['id' => $id, 'amount' => $amount];

        foreach ($state['processed'] as $processed) {
            if ($processed['id'] === $id) {
                return ['kind' => 'declinedDuplicate', 'state' => $state];
            }
        }

        if ($amount <= 0) {
            return ['kind' => 'declinedInvalidAmount', 'state' => $state];
        }

        if ($this->exceedsCap($state['refunded'], $amount, $state['captured'])) {
            return ['kind' => 'declinedExceedsCap', 'state' => $state];
        }

        if ($outcome === 'missing') {
            return ['kind' => 'missingOutcome', 'state' => $state];
        }

        if ($outcome === 'declined') {
            return ['kind' => 'declinedByGateway', 'state' => $this->applyDeclined($state, $request)];
        }

        if ($outcome !== 'processed') {
            throw new InvalidArgumentException("Unknown controlled outcome: {$outcome}");
        }

        $next = $state;
        $next['refunded'] += $amount;
        $next['processed'][] = $request;

        return ['kind' => 'processed', 'state' => $next];
    }

    /**
     * @param  State  $state
     * @param  Request  $request
     * @return State
     */
    protected function applyDeclined(array $state, array $request): array
    {
        $state['declined'][] = $request;

        return $state;
    }

    protected function exceedsCap(int $refunded, int $amount, int $captured): bool
    {
        return $refunded + $amount > $captured;
    }
}
