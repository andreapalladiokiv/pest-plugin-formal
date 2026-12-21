<?php

declare(strict_types=1);

namespace Pest\Formal\Domain\Contract;

use RuntimeException;

/**
 * @api
 */
final class DomainContractViolation extends RuntimeException
{
    public function __construct(
        public readonly DomainContractReport $report,
    ) {
        parent::__construct($report->describe());
    }
}
