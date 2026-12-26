<?php

declare(strict_types=1);

namespace PestFormalFixture\ProofAudit;

use Pest\Formal\Dsl\PropertyParser;
use Pest\Formal\Dsl\PropertySpecification;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;

function vacuousIntegerContradiction(): PropertySpecification
{
    return (new PropertyParser())->parse(
        'vacuous integer contradiction',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x)
            => $x < 0 && $x >= 0,
        fn($x)
            => $x > 100,
    );
}

function vacuousEqualityContradiction(): PropertySpecification
{
    return (new PropertyParser())->parse(
        'vacuous equality contradiction',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x)
            => $x !== $x,
        fn($x)
            => $x > 100,
    );
}

function vacuousBooleanFalse(): PropertySpecification
{
    return (new PropertyParser())->parse(
        'vacuous boolean false',
        [new VariableBinding('flag', ExpressionType::Boolean)],
        fn($flag)
            => $flag && false,
        fn($flag)
            => $flag,
    );
}

function unsupportedMultiplication(): PropertySpecification
{
    return (new PropertyParser())->parse(
        'unsupported multiplication',
        [
            new VariableBinding('x', ExpressionType::Integer),
            new VariableBinding('y', ExpressionType::Integer),
        ],
        fn($x, $y)
            => $x * $y > 0,
        fn($x, $y)
            => $x > 0,
    );
}

function unsupportedBooleanNegation(): PropertySpecification
{
    return (new PropertyParser())->parse(
        'unsupported boolean negation',
        [new VariableBinding('flag', ExpressionType::Boolean)],
        fn($flag)
            => ! $flag,
        fn($flag)
            => $flag,
    );
}

function unsupportedFunctionCall(): PropertySpecification
{
    return (new PropertyParser())->parse(
        'unsupported function call',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x)
            => strlen((string) $x) > 0,
        fn($x)
            => $x > 0,
    );
}

function unsupportedLooseComparison(): PropertySpecification
{
    return (new PropertyParser())->parse(
        'unsupported loose comparison',
        [new VariableBinding('x', ExpressionType::Integer)],
        fn($x)
            => $x == 0,
        fn($x)
            => $x >= 0,
    );
}
