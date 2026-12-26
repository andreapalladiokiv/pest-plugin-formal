<?php

declare(strict_types=1);

namespace Pest\Formal\Verification;

/**
 * @api
 */
final readonly class AxiomPolicy
{
    /** @var list<string> */
    public const array STANDARD_AXIOMS = [
        'propext',
        'Classical.choice',
        'Quot.sound',
    ];

    /**
     * `sorryAx` is reserved and can never be allowed: a proof that depends on
     * `sorry`, directly or transitively, is never complete.
     *
     * @param  list<string>  $allowedAxioms
     */
    public function __construct(
        public array $allowedAxioms = self::STANDARD_AXIOMS,
    ) {}

    public static function standard(): self
    {
        return new self();
    }

    public function isAllowed(string $axiom): bool
    {
        return $axiom !== 'sorryAx' && in_array($axiom, $this->allowedAxioms, true);
    }

    /**
     * @param  list<string>  $axioms
     * @return list<string>
     */
    public function disallowed(array $axioms): array
    {
        $disallowed = [];

        foreach ($axioms as $axiom) {
            if (! $this->isAllowed($axiom)) {
                $disallowed[] = $axiom;
            }
        }

        return array_values(array_unique($disallowed));
    }
}
