<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Closure;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\ResultExpression;
use Pest\Formal\Expression\SourceSpan;
use Pest\Formal\Expression\ThisExpression;
use Pest\Formal\Expression\VariableBinding;

/**
 * Method signature information needed to parse the result call notation of a
 * contract clause, the first closure parameter carrying the result, and the
 * method receiver for `$this`, `self` and `static`.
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
        public ?ExpressionType $resultType,
        public bool $isStatic = false,
        public ?string $resultEnumClass = null,
        public ?string $resultValueObjectClass = null,
        public ?ValueObjectMappingRegistry $mappings = null,
        /** @var (Closure(string): string)|null */
        public ?Closure $classNameResolver = null,
        public ?string $contractClass = null,
        public bool $contractIsEnum = false,
        public ?string $receiverVariableName = null,
        public bool $thisSyntaxAllowed = true,
        public ?string $constantClass = null,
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

    public function isConstructor(): bool
    {
        return strcasecmp($this->methodName, '__construct') === 0;
    }

    public function resultExpression(SourceSpan $span): ResultExpression
    {
        if ($this->resultType === null) {
            throw new ParseException(
                $span,
                'Invariant condition has no result value; an invariant may read $this->field and class constants only.',
            );
        }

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

    public function receiverExpression(SourceSpan $span): ThisExpression
    {
        if ($this->isStatic) {
            throw new ParseException(
                $span,
                "\$this is not available in static method " . (string) $this->contractClass . "::{$this->methodName}(); static methods have no receiver object.",
            );
        }

        if ($this->kind === ContractClauseKind::Requires && $this->isConstructor()) {
            throw new ParseException(
                $span,
                "\$this is not available in Requires of constructor {$this->contractClass}::__construct(): constructor Requires is a condition on the arguments; use parameters only, and state properties of every object in #[Invariant] or Ensures.",
            );
        }

        $class = $this->contractClass;

        if ($class === null || $class === '') {
            throw new ParseException($span, "\$this is only supported for contracts on a class or enum method.");
        }

        if ($this->contractIsEnum || enum_exists($class)) {
            return new ThisExpression(type: ExpressionType::Enum, enumClass: $class, span: $span);
        }

        if (! class_exists($class)) {
            throw new ParseException($span, "\$this refers to unknown class {$class}.");
        }

        return new ThisExpression(type: ExpressionType::ValueObject, valueObjectClass: $class, span: $span);
    }

    public function forClosure(?string $receiverVariableName): self
    {
        return new self(
            kind: $this->kind,
            methodName: $this->methodName,
            parameters: $this->parameters,
            resultType: $this->resultType,
            isStatic: $this->isStatic,
            resultEnumClass: $this->resultEnumClass,
            resultValueObjectClass: $this->resultValueObjectClass,
            mappings: $this->mappings,
            classNameResolver: $this->classNameResolver,
            contractClass: $this->contractClass,
            contractIsEnum: $this->contractIsEnum,
            receiverVariableName: $receiverVariableName,
            thisSyntaxAllowed: false,
            constantClass: $this->constantClass,
        );
    }
}
