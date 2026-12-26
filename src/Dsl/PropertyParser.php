<?php

declare(strict_types=1);

namespace Pest\Formal\Dsl;

use Closure;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableEnvironment;

/**
 * @api
 */
final class PropertyParser
{
    public function __construct(
        private readonly SymbolicExpressionParser $expressions = new SymbolicExpressionParser(),
    ) {}

    /**
     * @param  list<VariableBinding>  $bindings
     */
    public function parse(string $name, array $bindings, Closure $assumption, Closure $conclusion): PropertySpecification
    {
        $environment = new VariableEnvironment($bindings);
        $assumptionExpression = $this->expressions->parse($assumption, $environment);

        if ($assumptionExpression->type() !== ExpressionType::Boolean) {
            $span = $assumptionExpression->span();
            throw new ParseException($span, 'The assuming closure must evaluate to a Boolean expression.');
        }

        $conclusionExpression = $this->expressions->parse($conclusion, $environment);

        if ($conclusionExpression->type() !== ExpressionType::Boolean) {
            $span = $conclusionExpression->span();
            throw new ParseException($span, 'The that closure must evaluate to a Boolean expression.');
        }

        return new PropertySpecification($name, array_values($environment->bindings()), $assumptionExpression, $conclusionExpression);
    }
}
