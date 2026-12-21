<?php

declare(strict_types=1);

use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;

return (new PropertyParser)->parse(
    'report property non-negative',
    [new VariableBinding('x', ExpressionType::Integer)],
    fn ($x) => 0 <= $x,
    fn ($x) => $x >= 0,
);
