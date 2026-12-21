<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class MatchArm
{
    /**
     * @param  non-empty-list<EnumCaseReference>  $cases
     */
    public function __construct(
        public array $cases,
        public Expression $result,
        public SourceSpan $span,
    ) {
        if ($cases === []) {
            throw new InvalidArgumentException('A match arm must name at least one finite enum case.');
        }
    }
}
