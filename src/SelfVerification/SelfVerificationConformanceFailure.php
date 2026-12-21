<?php

declare(strict_types=1);

namespace Pest\Formal\SelfVerification;

/**
 * One sampled divergence between the PHP implementation and the Lean model.
  * @api
 */
final readonly class SelfVerificationConformanceFailure
{
    public function __construct(
        public string $kind,
        public string $sample,
        public string $expected,
        public string $observed,
        public string $message,
    ) {}

    public function describe(): string
    {
        return implode("\n", [
            'Self-verification conformance failure',
            "Kind: {$this->kind}",
            "Sample: {$this->sample}",
            "Expected: {$this->expected}",
            "Observed: {$this->observed}",
            "Message: {$this->message}",
            'Replay: lake env lean --run lean/Formal/SelfVerificationFixture.lean',
        ]);
    }
}
