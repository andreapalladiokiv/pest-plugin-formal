<?php

declare(strict_types=1);

namespace Pest\Formal\Conformance;

use Pest\Formal\Refund\Outcome;
use Pest\Formal\Refund\RefundRequest;
use Pest\Formal\Refund\RefundState;

/**
 * Implemented by the independent PHP example implementation (or a fixture
 * adapter around it) that is compared with the generated Lean scenarios.
  * @api
  */
interface RefundImplementation
{
    public function submit(RefundState $state, RefundRequest $request, Outcome $outcome): RefundExecution;
}
