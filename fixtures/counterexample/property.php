<?php

declare(strict_types=1);

use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;

return (new PropertyParser())->parse(
    'refund off-by-one witness',
    [
        new VariableBinding('captured', ExpressionType::Integer),
        new VariableBinding('refunded', ExpressionType::Integer),
        new VariableBinding('amount', ExpressionType::Integer),
    ],
    fn($captured, $refunded, $amount) => 0 <= $refunded && $refunded <= $captured && 0 < $amount,
    fn($captured, $refunded, $amount) => $refunded + $amount <= $captured,
);
