<?php

declare(strict_types=1);

namespace PestFormalFixture\Refund;

use Pest\Formal\Conformance\RefundExecution;
use Pest\Formal\Conformance\RefundImplementation;
use Pest\Formal\Refund\Outcome;
use Pest\Formal\Refund\RefundRequest;
use Pest\Formal\Refund\RefundState;
use Pest\Formal\Refund\StepKind;

final class FixtureRefundImplementation implements RefundImplementation
{
    public function __construct(private readonly RefundService $service) {}

    public function submit(RefundState $state, RefundRequest $request, Outcome $outcome): RefundExecution
    {
        $rawState = [
            'captured' => $state->captured,
            'refunded' => $state->refunded,
            'processed' => array_map(static fn (RefundRequest $record): array => ['id' => $record->id, 'amount' => $record->amount], $state->processed),
            'declined' => array_map(static fn (RefundRequest $record): array => ['id' => $record->id, 'amount' => $record->amount], $state->declined),
        ];

        $result = $this->service->submit($rawState, $request->id, $request->amount, $outcome->value);
        $next = $result['state'];

        return new RefundExecution(
            StepKind::from($result['kind']),
            new RefundState(
                captured: $next['captured'],
                refunded: $next['refunded'],
                processed: array_map(static fn (array $record): RefundRequest => new RefundRequest($record['id'], $record['amount']), $next['processed']),
                declined: array_map(static fn (array $record): RefundRequest => new RefundRequest($record['id'], $record['amount']), $next['declined']),
            ),
        );
    }
}
