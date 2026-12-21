<?php

declare(strict_types=1);

namespace Pest\Formal\Conformance;

use PHPUnit\Framework\AssertionFailedError;

/**
 * @api
 */
final class ConformanceFailed extends AssertionFailedError
{
    public function __construct(public readonly ConformanceReport $report)
    {
        parent::__construct($report->describe());
    }
}
