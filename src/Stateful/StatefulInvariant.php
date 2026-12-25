<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

use Closure;
use InvalidArgumentException;

/**
 * A state invariant with both an executable PHP predicate and the explicit
 * Lean proposition/proofs used to generate base and preservation obligations.
 * The Lean fields are an explicit model adapter; PHP source is never translated.
  * @api
  */
final readonly class StatefulInvariant
{
    /**
     * @param  Closure(mixed): bool  $predicate
     */
    public function __construct(
        public string $name,
        public Closure $predicate,
        public string $leanExpression,
        public string $leanBaseProof,
        public string $leanPreservationProof,
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_\']*$/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid invariant name: {$name}");
        }

        if (trim($leanExpression) === '') {
            throw new InvalidArgumentException("Invariant {$name} requires a Lean expression.");
        }

        if (trim($leanBaseProof) === '' || trim($leanPreservationProof) === '') {
            throw new InvalidArgumentException("Invariant {$name} requires base and preservation proof scripts.");
        }
    }

    public function holds(mixed $state): bool
    {
        return ($this->predicate)($state) === true;
    }
}
