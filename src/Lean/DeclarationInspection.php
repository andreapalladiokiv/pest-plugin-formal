<?php

declare(strict_types=1);

namespace Pest\Formal\Lean;

/**
 * @api
 */
final readonly class DeclarationInspection
{
    /** @var list<string> */
    public readonly array $axioms;

    /**
     * @param  array<array-key, string>  $axioms
     */
    public function __construct(
        public string $name,
        public DeclarationKind $kind,
        public string $proposition,
        array $axioms,
        public ?bool $statementMatches = null,
        public ?string $expectedError = null,
    ) {
        $this->axioms = array_values($axioms);
    }
}
