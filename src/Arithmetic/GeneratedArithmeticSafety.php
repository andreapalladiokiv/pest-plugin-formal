<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

/**
 * @api
 */
final readonly class GeneratedArithmeticSafety
{
    /**
     * @param  list<ArithmeticSafetyObligation>  $obligations
     * @param  array<string, string>  $hygienicNames
     */
    public function __construct(
        public string $module,
        public string $namespace,
        public string $source,
        public array $obligations,
        public array $hygienicNames,
        public string $specificationName,
        public string $expression,
        public string $precondition,
    ) {}

    /**
     * @return list<ArithmeticSafetyObligation>
     */
    public function rangeObligations(): array
    {
        return array_values(array_filter(
            $this->obligations,
            static fn (ArithmeticSafetyObligation $obligation): bool => $obligation->kind === ArithmeticObligationKind::Range,
        ));
    }

    /**
     * @return list<ArithmeticSafetyObligation>
     */
    public function divisorObligations(): array
    {
        return array_values(array_filter(
            $this->obligations,
            static fn (ArithmeticSafetyObligation $obligation): bool => $obligation->kind === ArithmeticObligationKind::ValidDivisor,
        ));
    }
}
