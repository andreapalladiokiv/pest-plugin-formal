<?php

declare(strict_types=1);

namespace Pest\Formal\Report;

use PHPUnit\Framework\AssertionFailedError;

/**
 * @api
 */
final class ContractCheckFailed extends AssertionFailedError
{
    public function __construct(public readonly ContractEvidence $evidence)
    {
        parent::__construct($evidence->describe());
    }
}
