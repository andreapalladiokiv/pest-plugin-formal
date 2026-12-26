<?php

declare(strict_types=1);

use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;

return (new PropertyParser())->parse(
    'a transfer within the available balance leaves a non-negative remainder',
    [
        new VariableBinding('available', ExpressionType::Integer),
        new VariableBinding('amount', ExpressionType::Integer),
    ],
    fn($available, $amount)
        => 0 <= $amount && $amount <= $available,
    fn($available, $amount)
        => 0 <= $available - $amount,
);
