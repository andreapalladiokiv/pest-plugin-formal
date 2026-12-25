<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use InvalidArgumentException;
use Pest\Formal\Expression\SourceSpan;

/**
 * Fail-closed diagnostic for an opt-in domain mapping or domain value. Every
 * rejection carries the exact PHP source location when one is available.
  * @api
  */
final class DomainDefinitionException extends InvalidArgumentException
{
    public function __construct(
        public readonly SourceSpan $span,
        public readonly string $reason,
    ) {
        parent::__construct("{$span->format()}: {$reason}");
    }
}
