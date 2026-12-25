<?php

declare(strict_types=1);

namespace Pest\Formal\Conformance;

use Pest\Formal\Refund\RefundState;
use Pest\Formal\Refund\StepKind;

/**
 * @api
 */
final readonly class RefundExecution
{
    public function __construct(
        public StepKind $kind,
        public RefundState $state,
    ) {}
}
