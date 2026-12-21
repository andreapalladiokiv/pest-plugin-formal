<?php

declare(strict_types=1);

namespace PestFormalManual;

use InvalidArgumentException;

/**
 * Independent PHP example implementation used by the 1.0 manual fixture.
 */
final class ManualRefundService
{
    /**
     * @param  array{captured:int, refunded:int, processed:list<array{id:int, amount:int}>, declined:list<array{id:int, amount:int}>}  $state
     * @return array{kind:string, state:array{captured:int, refunded:int, processed:list<array{id:int, amount:int}>, declined:list<array{id:int, amount:int}>}}
     */
    public function submit(array $state, int $id, int $amount, string $outcome): array
    {
        foreach ($state['processed'] as $processed) {
            if ($processed['id'] === $id) {
                return ['kind' => 'declinedDuplicate', 'state' => $state];
            }
        }

        if ($amount <= 0) {
            return ['kind' => 'declinedInvalidAmount', 'state' => $state];
        }

        if ($state['refunded'] + $amount > $state['captured']) {
            return ['kind' => 'declinedExceedsCap', 'state' => $state];
        }

        if ($outcome === 'missing') {
            return ['kind' => 'missingOutcome', 'state' => $state];
        }

        if ($outcome === 'declined') {
            $state['declined'][] = ['id' => $id, 'amount' => $amount];

            return ['kind' => 'declinedByGateway', 'state' => $state];
        }

        if ($outcome !== 'processed') {
            throw new InvalidArgumentException("Unknown outcome: {$outcome}");
        }

        $state['refunded'] += $amount;
        $state['processed'][] = ['id' => $id, 'amount' => $amount];

        return ['kind' => 'processed', 'state' => $state];
    }
}
