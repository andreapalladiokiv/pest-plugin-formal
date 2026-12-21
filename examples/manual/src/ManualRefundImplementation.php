<?php

declare(strict_types=1);

namespace PestFormalManual;

use Pest\Formal\Conformance\RefundExecution;
use Pest\Formal\Conformance\RefundImplementation;
use Pest\Formal\Refund\Outcome;
use Pest\Formal\Refund\RefundRequest;
use Pest\Formal\Refund\RefundState;
use Pest\Formal\Refund\StepKind;

final class ManualRefundImplementation implements RefundImplementation
{
    public function __construct(private readonly ManualRefundService $service = new ManualRefundService) {}

    public function submit(RefundState $state, RefundRequest $request, Outcome $outcome): RefundExecution
    {
        $result = $this->service->submit([
            'captured' => $state->captured,
            'refunded' => $state->refunded,
            'processed' => array_map(static fn (RefundRequest $item): array => ['id' => $item->id, 'amount' => $item->amount], $state->processed),
            'declined' => array_map(static fn (RefundRequest $item): array => ['id' => $item->id, 'amount' => $item->amount], $state->declined),
        ], $request->id, $request->amount, $outcome->value);
        $next = $result['state'];

        return new RefundExecution(
            StepKind::from($result['kind']),
            new RefundState(
                captured: $next['captured'],
                refunded: $next['refunded'],
                processed: array_map(static fn (array $item): RefundRequest => new RefundRequest($item['id'], $item['amount']), $next['processed']),
                declined: array_map(static fn (array $item): RefundRequest => new RefundRequest($item['id'], $item['amount']), $next['declined']),
            ),
        );
    }
}
