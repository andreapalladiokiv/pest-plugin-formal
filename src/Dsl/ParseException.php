<?php

declare(strict_types=1);

namespace Pest\Formal\Dsl;

use Pest\Formal\Expression\SourceSpan;
use RuntimeException;

/**
 * @api
 */
final class ParseException extends RuntimeException
{
    public function __construct(
        public readonly ?SourceSpan $span,
        public readonly string $reason,
    ) {
        parent::__construct(($span !== null ? $span->format() . ': ' : '') . $reason);
    }
}
