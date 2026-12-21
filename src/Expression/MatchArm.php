<?php

declare(strict_types=1);

namespace Pest\Formal\Expression;

use InvalidArgumentException;

/**
 * @api
 */
final readonly class MatchArm
{
    /** @var non-empty-list<EnumCaseReference> */
    public array $cases;

    /**
     * @param  list<EnumCaseReference>  $cases
     */
    public function __construct(
        array $cases,
        public Expression $result,
        public SourceSpan $span,
    ) {
        if ($cases === []) {
            throw new InvalidArgumentException('A match arm must name at least one finite enum case.');
        }

        $this->cases = $cases;
    }
}
