<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

use Pest\Formal\Verification\VerificationResult;

/**
 * @api
 */
final readonly class ArithmeticObligationResult
{
    public function __construct(
        public ArithmeticSafetyObligation $obligation,
        public VerificationResult $verification,
    ) {}

    public function isVerified(): bool
    {
        return $this->verification->isVerified();
    }
}
