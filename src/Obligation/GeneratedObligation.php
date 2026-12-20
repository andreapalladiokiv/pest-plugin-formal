<?php

declare(strict_types=1);

namespace Pest\Formal\Obligation;

final readonly class GeneratedObligation
{
    /**
     * @param  array<string, string>  $hygienicNames  Maps user variable names to Lean binders.
     */
    public function __construct(
        public string $module,
        public string $namespace,
        public string $theorem,
        public string $declaration,
        public string $proposition,
        public string $source,
        public array $hygienicNames,
    ) {}
}
