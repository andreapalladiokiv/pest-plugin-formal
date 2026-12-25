<?php

declare(strict_types=1);

namespace PestFormalFixture\PhpSemantics;

final class SubtractionMethod
{
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }

    public function subWithoutReturnType(int $a, int $b): int|float
    {
        return $a - $b;
    }
}

final class AverageCalculation
{
    public function average(int $a, int $b): int
    {
        return intdiv($a + $b, 2);
    }

    public function averageWithoutReturnType(int $a, int $b): int|float
    {
        return ($a + $b) / 2;
    }
}

final class DivisionMethod
{
    public function divide(int $a, int $b): int
    {
        return intdiv($a, $b);
    }
}
