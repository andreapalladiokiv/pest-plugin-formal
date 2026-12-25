<?php

declare(strict_types=1);

namespace Pest\Formal\Proof;

use Pest\Formal\Verification\VerificationResult;
use PHPUnit\Framework\AssertionFailedError;

/**
 * @api
 */
final class ProofVerificationFailed extends AssertionFailedError
{
    public function __construct(public readonly VerificationResult $result)
    {
        parent::__construct($result->describe());
    }
}
