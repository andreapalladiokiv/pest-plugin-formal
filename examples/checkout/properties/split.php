<?php

declare(strict_types=1);

use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;

return (new PropertyParser())->parse(
    'split installments cover the full total',
    [
        new VariableBinding('total', ExpressionType::Integer),
        new VariableBinding('first', ExpressionType::Integer),
        new VariableBinding('second', ExpressionType::Integer),
    ],
    fn($total, $first, $second)
        => 0 <= $total
        && 0 <= $first && $first <= $total
        && 0 <= $second && $second <= $total
        && $first === $second
        && $first + $first <= $total
        && $total <= $first + $first + 1,
    fn($total, $first, $second)
        => $total <= $first + $second,
);
