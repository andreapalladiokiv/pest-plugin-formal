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
     * @param  array<array-key, mixed>  $cases
     */
    public function __construct(
        array $cases,
        public Expression $result,
        public SourceSpan $span,
    ) {
        if (! array_is_list($cases)) {
            throw new InvalidArgumentException('Match arm cases must be a list of EnumCaseReference instances.');
        }

        if ($cases === []) {
            throw new InvalidArgumentException('A match arm must name at least one finite enum case.');
        }

        $resolved = [];

        foreach ($cases as $case) {
            if (! $case instanceof EnumCaseReference) {
                throw new InvalidArgumentException('Match arm cases must contain only EnumCaseReference instances.');
            }

            $resolved[] = $case;
        }

        $this->cases = $resolved;
    }
}
