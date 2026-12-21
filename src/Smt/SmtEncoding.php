<?php

declare(strict_types=1);

namespace Pest\Formal\Smt;

final readonly class SmtEncoding
{
    /**
     * @param  array<string, string>  $symbols  Maps variable names to SMT symbols.
     * @param  array<string, string>  $types  Maps variable names to Int or Bool.
     */
    public function __construct(
        public string $declarations,
        public string $assumption,
        public string $violation,
        public array $symbols,
        public array $types,
    ) {}
}
