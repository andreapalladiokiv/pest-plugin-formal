<?php

declare(strict_types=1);

namespace PestFormalFixture\Extraction;

final class PureSubtraction
{
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }

    public function isOrdered(int $a, int $b): bool
    {
        return $a <= $b;
    }
}

final class SideEffectMethod
{
    public function mutationStatement(int $a): int
    {
        $a++;

        return $a;
    }

    public function mutationExpression(int $a): int
    {
        return $a++;
    }
}

final class DynamicCallMethod
{
    public function invoke(int $a): int
    {
        return $a($a);
    }

    public function helperCall(int $a): int
    {
        return $this->helper($a);
    }
}

final class ControlFlowMethod
{
    public function branch(int $a, int $b): int
    {
        if ($a > $b) {
            return $a;
        }

        return $b;
    }

    public function loop(int $a): int
    {
        while ($a > 0) {
            $a = $a - 1;
        }

        return $a;
    }

    public function matchExpr(int $a): int
    {
        return match ($a) {
            default => $a,
        };
    }
}

final class UnsupportedExpressionMethod
{
    private int $value = 0;

    public function loose(int $a, int $b): bool
    {
        return $a == $b;
    }

    public function cast(int $a): int
    {
        return (int) $a;
    }

    public function propertyAccess(int $a): int
    {
        return $this->value;
    }

    public function product(int $a, int $b): int
    {
        return $a * $b;
    }
}

final class UnsupportedSignatureMethod
{
    public function badType(string $a): int
    {
        return 1;
    }

    public function noReturnType(int $a)
    {
        return $a;
    }

    public function defaultParam(int $a = 1): int
    {
        return $a;
    }
}

class NotFinalClass
{
    public function sub(int $a, int $b): int
    {
        return $a - $b;
    }
}

enum ExtractedMode
{
    case Only;
}

final class ReturnTypeMismatchMethod
{
    public function intReturnsBool(int $a): int
    {
        return $a <= 5;
    }

    public function boolReturnsInt(int $a): bool
    {
        return $a + 100;
    }

    public function intReturnsEnum(int $a): int
    {
        return ExtractedMode::Only;
    }
}
