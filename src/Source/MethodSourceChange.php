<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

/**
 * Differences between two recorded identities of the same source method.
 */
final readonly class MethodSourceChange
{
    public function __construct(
        public bool $fileChanged,
        public bool $signatureChanged,
        public bool $bodyChanged,
        public bool $fingerprintChanged,
        public string $previousFingerprint,
        public string $currentFingerprint,
    ) {}

    public function hasChanged(): bool
    {
        return $this->fileChanged || $this->signatureChanged || $this->bodyChanged || $this->fingerprintChanged;
    }

    public function describe(): string
    {
        return sprintf(
            'fileChanged=%s signatureChanged=%s bodyChanged=%s fingerprintChanged=%s (%s -> %s)',
            $this->fileChanged ? 'yes' : 'no',
            $this->signatureChanged ? 'yes' : 'no',
            $this->bodyChanged ? 'yes' : 'no',
            $this->fingerprintChanged ? 'yes' : 'no',
            $this->previousFingerprint,
            $this->currentFingerprint,
        );
    }
}
