<?php

declare(strict_types=1);

namespace Pest\Formal\Refund;

use InvalidArgumentException;
use Pest\Formal\Expression\BigInteger;

/**
 * Exact comparisons and checked signed 64-bit addition shared by the refund
 * model paths. Never relies on native PHP addition near PHP_INT_MIN/MAX,
 * where PHP would promote the result to float.
  * @api
  */
final class Int64
{
    public static function compareSumTo(int $left, int $right, int $limit): int
    {
        return BigInteger::fromInt($left)
            ->add(BigInteger::fromInt($right))
            ->compareTo(BigInteger::fromInt($limit));
    }

    public static function sumExceeds(int $left, int $right, int $limit): bool
    {
        return self::compareSumTo($left, $right, $limit) > 0;
    }

    public static function add(int $left, int $right, string $field = 'integer'): int
    {
        $sum = BigInteger::fromInt($left)->add(BigInteger::fromInt($right));

        try {
            return $sum->toInt($field);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException(
                "Checked 64-bit addition overflowed for {$field}: {$left} + {$right} = {$sum}.",
                0,
                $exception,
            );
        }
    }
}
