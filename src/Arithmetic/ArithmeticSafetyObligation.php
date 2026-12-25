<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

/**
 * @api
 */
final readonly class ArithmeticSafetyObligation
{
    public function __construct(
        public ArithmeticObligationKind $kind,
        public string $path,
        public string $theorem,
        public string $declaration,
        public string $proposition,
        public string $description,
        public string $module,
        public string $source,
    ) {}
}
