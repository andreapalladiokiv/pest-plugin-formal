<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

/**
 * Deterministic integer boundary pairs for differential comparison with PHP.
  * @api
  */
final class ArithmeticEdgeCases
{
    /**
     * Ordered from the signed minimum through zero to the signed maximum,
     * including neighbours of each bound.
     *
     * @return list<int>
     */
    public static function boundaryValues(): array
    {
        return [
            PHP_INT_MIN,
            PHP_INT_MIN + 1,
            -2,
            -1,
            0,
            1,
            2,
            PHP_INT_MAX - 1,
            PHP_INT_MAX,
        ];
    }

    /**
     * @param  list<int>|null  $values
     * @return list<ArithmeticBoundaryCase>
     */
    public static function generate(?array $values = null): array
    {
        $values ??= self::boundaryValues();
        $cases = [];

        foreach (ArithmeticOperation::cases() as $operation) {
            foreach ($values as $left) {
                foreach ($values as $right) {
                    $cases[] = new ArithmeticBoundaryCase($operation, $left, $right);
                }
            }
        }

        return $cases;
    }
}
