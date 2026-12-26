<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

use Pest\Formal\Expression\SourceSpan;

/**
 * Recorded identity of an exact PHP source method. File content, signature and
 * body are hashed separately so callers can detect source changes without
 * executing the method.
 */
final readonly class MethodSource
{
    public const string FINGERPRINT_ALGORITHM = 'sha256-method-v1';

    public function __construct(
        public string $className,
        public string $methodName,
        public string $file,
        public string $fileHash,
        public string $signature,
        public string $signatureHash,
        public string $bodyHash,
        public string $fingerprint,
        public SourceSpan $span,
        public string $classModifiers = '',
        public string $classAttributesHash = '',
        public string $methodAttributesHash = '',
        public string $declarationHash = '',
    ) {}

    public static function resolve(string $class, string $method): self
    {
        return (new SourceMethodLocator())->locate($class, $method)->source;
    }

    public function fileIdentity(): string
    {
        return $this->file . '@' . $this->fileHash;
    }

    public function target(): string
    {
        return $this->className . '::' . $this->methodName;
    }

    public function changesFrom(self $previous): MethodSourceChange
    {
        return new MethodSourceChange(
            fileChanged: $previous->file !== $this->file || $previous->fileHash !== $this->fileHash,
            signatureChanged: $previous->signatureHash !== $this->signatureHash,
            bodyChanged: $previous->bodyHash !== $this->bodyHash,
            fingerprintChanged: $previous->fingerprint !== $this->fingerprint,
            previousFingerprint: $previous->fingerprint,
            currentFingerprint: $this->fingerprint,
        );
    }

    public function describe(): string
    {
        return sprintf(
            '%s at %s (fingerprint=%s, file=%s, signature=%s, body=%s)',
            $this->target(),
            $this->span->format(),
            $this->fingerprint,
            $this->fileHash,
            $this->signatureHash,
            $this->bodyHash,
        );
    }
}
