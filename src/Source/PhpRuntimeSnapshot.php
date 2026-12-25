<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

/**
 * Observed PHP runtime identity used to compare a declared target platform
 * against the executing process. Tests may supply an explicit snapshot to
 * exercise mismatch rejection without changing the host runtime.
 *
 * @internal
 */
final readonly class PhpRuntimeSnapshot
{
    public function __construct(
        public string $phpVersion,
        public int $intSize,
        public int $intMin,
        public int $intMax,
    ) {}

    public static function current(): self
    {
        return new self(
            phpVersion: PHP_VERSION,
            intSize: PHP_INT_SIZE,
            intMin: PHP_INT_MIN,
            intMax: PHP_INT_MAX,
        );
    }

    public function describe(): string
    {
        return sprintf(
            'PHP %s, %d-byte integers %d..%d',
            $this->phpVersion,
            $this->intSize,
            $this->intMin,
            $this->intMax,
        );
    }
}
