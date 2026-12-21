<?php

declare(strict_types=1);

namespace PestFormalFixture\Refund;

/**
 * Injected accounting defect: counts declined gateway refunds in the running
 * refunded total even though they were not processed.
 */
final class DeclinedAccountingRefundService extends RefundService
{
    protected function applyDeclined(array $state, array $request): array
    {
        $state = parent::applyDeclined($state, $request);
        $state['refunded'] += $request['amount'];

        return $state;
    }
}
