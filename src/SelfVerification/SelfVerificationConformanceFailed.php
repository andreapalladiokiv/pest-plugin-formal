<?php

declare(strict_types=1);

namespace Pest\Formal\SelfVerification;

use PHPUnit\Framework\AssertionFailedError;

/**
 * Raised when sampled PHP conformance disagrees with the Lean model.
  * @api
 */
final class SelfVerificationConformanceFailed extends AssertionFailedError
{
    public function __construct(public readonly SelfVerificationConformanceReport $report)
    {
        parent::__construct($report->describe());
    }
}
