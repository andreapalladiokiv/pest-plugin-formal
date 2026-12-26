<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Closure;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\ResultExpression;
use Pest\Formal\Expression\SourceSpan;
use Pest\Formal\Expression\VariableBinding;

/**
 * Method signature information needed to parse the result call notation of a
 * contract clause, and the first closure parameter carrying the result.
 *
 * @internal
 */
final readonly class ContractExpressionContext
{
    /**
     * @param  list<VariableBinding>  $parameters
     */
    public function __construct(
        public ContractClauseKind $kind,
        public string $methodName,
        public array $parameters,
        public ExpressionType $resultType,
        public bool $isStatic = false,
        public ?string $resultEnumClass = null,
        public ?string $resultValueObjectClass = null,
        public ?ValueObjectMappingRegistry $mappings = null,
        /** @var (Closure(string): string)|null */
        public ?Closure $classNameResolver = null,
    ) {}

    /**
     * @return list<string>
     */
    public function parameterNames(): array
    {
        return array_map(
            static fn(VariableBinding $parameter): string => $parameter->name,
            $this->parameters,
        );
    }

    public function resultExpression(SourceSpan $span): ResultExpression
    {
        return new ResultExpression(
            methodName: $this->methodName,
            arguments: $this->parameterNames(),
            static: $this->isStatic,
            type: $this->resultType,
            enumClass: $this->resultEnumClass,
            span: $span,
            valueObjectClass: $this->resultValueObjectClass,
        );
    }
}
