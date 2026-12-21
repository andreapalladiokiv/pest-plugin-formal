<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

/**
 * @api
 */
final readonly class DeclarationInspection
{
    /**
     * @param  list<string>  $axioms
     */
    public function __construct(
        public string $name,
        public DeclarationKind $kind,
        public string $proposition,
        public array $axioms,
        public ?bool $statementMatches = null,
        public ?string $expectedError = null,
    ) {}
}
