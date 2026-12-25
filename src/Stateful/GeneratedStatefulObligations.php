<?php

declare(strict_types=1);

namespace Pest\Formal\Stateful;

/**
 * @api
 */
final readonly class GeneratedStatefulObligations
{
    /**
     * @param  list<GeneratedStatefulObligation>  $obligations
     */
    public function __construct(
        public string $module,
        public string $namespace,
        public string $source,
        public array $obligations,
    ) {}

    /**
     * @return list<string>
     */
    public function declarations(): array
    {
        return array_map(static fn (GeneratedStatefulObligation $obligation): string => $obligation->declaration, $this->obligations);
    }

    /**
     * @return list<GeneratedStatefulObligation>
     */
    public function obligationsOfKind(StatefulObligationKind $kind): array
    {
        return array_values(array_filter(
            $this->obligations,
            static fn (GeneratedStatefulObligation $obligation): bool => $obligation->kind === $kind,
        ));
    }
}
