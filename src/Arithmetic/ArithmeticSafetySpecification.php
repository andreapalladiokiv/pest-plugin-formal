<?php

declare(strict_types=1);

namespace Pest\Formal\Arithmetic;

use InvalidArgumentException;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableEnvironment;

/**
 * An arithmetic expression and its explicit preconditions for the model-only
 * safety obligation boundary. Maximum scope values are declared precondition
 * facts; extraction from PHP source is not implied and remains no-go.
  * @api
  */
final readonly class ArithmeticSafetySpecification
{
    /**
     * @param  list<VariableBinding>  $bindings
     */
    public function __construct(
        public string $name,
        public array $bindings,
        public ArithmeticExpression $expression,
        public Expression $precondition,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Arithmetic safety specification name must not be empty.');
        }

        $environment = new VariableEnvironment($bindings);

        if ($environment->check($precondition) !== ExpressionType::Boolean) {
            throw new InvalidArgumentException('Arithmetic safety precondition must be a Boolean expression.');
        }

        foreach ($expression->variables() as $variable) {
            if (! $environment->has($variable)) {
                throw new InvalidArgumentException("Arithmetic expression references unknown variable: {$variable}");
            }

            if ($environment->typeOf($variable) !== ExpressionType::Integer) {
                throw new InvalidArgumentException("Arithmetic expression variable must have integer type: {$variable}");
            }
        }
    }
}
