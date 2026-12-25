<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

/**
 * @api
 */
final readonly class GeneratedStatefulObligation
{
    public function __construct(
        public string $invariant,
        public StatefulObligationKind $kind,
        public string $theorem,
        public string $declaration,
        public string $proposition,
    ) {}
}
