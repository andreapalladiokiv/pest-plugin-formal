<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Dsl\SymbolicExpressionParser;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\SourceSpan;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableEnvironment;
use Pest\Formal\Source\LocatedMethod;
use Pest\Formal\Source\SourceMethodLocator;
use PhpParser\Node\Attribute;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;

/**
 * Discovers a method contract from Pest declarations and optional PHP attributes
 * on the exact source method. Both declaration forms produce the same shared
 * MethodContract representation; conflicting declarations fail closed.
 *
 * @api
 */
final class MethodContractDiscovery
{
    private readonly ContractRegistry $registry;

    public function __construct(
        ?ContractRegistry $registry = null,
        private readonly SourceMethodLocator $locator = new SourceMethodLocator(),
        private readonly SymbolicExpressionParser $symbolic = new SymbolicExpressionParser(),
        private readonly ContractExpressionParser $attributeExpressions = new ContractExpressionParser(),
    ) {
        $this->registry = $registry ?? ContractRegistry::default();
    }

    public function discover(string $class, string $method): MethodContract
    {
        $located = $this->locator->locate($class, $method);
        $source = $located->source;
        $requestedClass = ltrim($class, '\\');

        [$parameters, $parameterBindings] = $this->resolveParameters($located);
        $result = $this->resolveResult($located);
        $requiresEnvironment = new VariableEnvironment($parameterBindings);
        $ensuresEnvironment = new VariableEnvironment($parameterBindings);
        $requiresContext = new ContractExpressionContext(
            kind: ContractClauseKind::Requires,
            methodName: $source->methodName,
            parameters: $parameterBindings,
            resultType: $result->type,
            resultEnumClass: $result->enumClass,
        );
        $ensuresContext = new ContractExpressionContext(
            kind: ContractClauseKind::Ensures,
            methodName: $source->methodName,
            parameters: $parameterBindings,
            resultType: $result->type,
            resultEnumClass: $result->enumClass,
        );

        $pestClauses = $this->uniqueClauses($this->pestClauses(
            $located,
            $requestedClass,
            $source->className,
            $requiresEnvironment,
            $ensuresEnvironment,
            $requiresContext,
            $ensuresContext,
        ));
        $attributeClauses = $this->uniqueClauses($this->attributeClauses(
            $located,
            $requiresEnvironment,
            $ensuresEnvironment,
            $requiresContext,
            $ensuresContext,
        ));

        if ($pestClauses !== [] && $attributeClauses !== []) {
            foreach ([ContractClauseKind::Requires, ContractClauseKind::Ensures] as $kind) {
                $pest = array_values(array_filter($pestClauses, static fn(ContractClause $clause): bool => $clause->kind === $kind));
                $attributes = array_values(array_filter($attributeClauses, static fn(ContractClause $clause): bool => $clause->kind === $kind));

                if ($this->canonicalList($pest) !== $this->canonicalList($attributes)) {
                    throw new ConflictingContractDeclaration(
                        $source->target(),
                        $kind,
                        $pest,
                        $attributes,
                    );
                }
            }
        }

        $clauses = $pestClauses !== [] ? $pestClauses : $attributeClauses;
        $requires = array_values(array_filter($clauses, static fn(ContractClause $clause): bool => $clause->kind === ContractClauseKind::Requires));
        $ensures = array_values(array_filter($clauses, static fn(ContractClause $clause): bool => $clause->kind === ContractClauseKind::Ensures));
        $sources = [];

        if ($pestClauses !== []) {
            $sources[] = ContractSource::Pest;
        }

        if ($attributeClauses !== []) {
            $sources[] = ContractSource::Attribute;
        }

        return new MethodContract(
            source: $source,
            parameters: $parameters,
            result: $result,
            requires: $requires,
            ensures: $ensures,
            sources: $sources,
        );
    }

    /**
     * @return array{list<ContractParameter>, list<VariableBinding>}
     */
    private function resolveParameters(LocatedMethod $located): array
    {
        $parameters = [];
        $bindings = [];

        foreach ($located->methodNode->getParams() as $param) {
            $paramSpan = $this->nodeSpan($located, $param);

            if (! $param->var instanceof \PhpParser\Node\Expr\Variable || ! is_string($param->var->name)) {
                throw new ParseException($paramSpan, 'Only simple named method parameters are supported in contracts.');
            }

            $name = $param->var->name;

            if ($param->byRef || $param->variadic || $param->default !== null) {
                throw new ParseException($paramSpan, "Contract parameter \${$name} must not be a reference, variadic or have a default value.");
            }

            [$type, $enumClass] = $this->resolveType($located, $param->type, $paramSpan, "parameter \${$name}");
            $parameters[] = new ContractParameter($name, $type, $paramSpan, $enumClass);
            $bindings[] = new VariableBinding($name, $type, $paramSpan, $enumClass);
        }

        return [$parameters, $bindings];
    }

    private function resolveResult(LocatedMethod $located): ContractResult
    {
        $methodSpan = $this->nodeSpan($located, $located->methodNode);
        [$type, $enumClass] = $this->resolveType($located, $located->methodNode->returnType, $methodSpan, 'return value');
        $returnType = $located->methodNode->returnType;
        $span = $returnType !== null ? $this->nodeSpan($located, $returnType) : $methodSpan;

        return new ContractResult($type, $span, $enumClass);
    }

    /**
     * @return array{ExpressionType, ?string}
     */
    private function resolveType(LocatedMethod $located, mixed $typeNode, SourceSpan $fallbackSpan, string $subject): array
    {
        if ($typeNode instanceof Identifier) {
            return match ($typeNode->toString()) {
                'int' => [ExpressionType::Integer, null],
                'bool' => [ExpressionType::Boolean, null],
                default => throw new ParseException(
                    $this->nodeSpan($located, $typeNode),
                    "Unsupported contract {$subject} type {$typeNode->toString()}; only int, bool and finite enum types are supported (value objects are not supported yet).",
                ),
            };
        }

        if ($typeNode instanceof Name) {
            $resolved = ltrim($typeNode->toString(), '\\');

            if (enum_exists($resolved)) {
                $enum = FiniteEnum::fromClass($resolved);

                return [ExpressionType::Enum, $enum->class];
            }

            if (class_exists($resolved)) {
                throw new ParseException(
                    $this->nodeSpan($located, $typeNode),
                    "Unsupported contract {$subject} type {$resolved}; value-object contract types are not supported yet (only int, bool and finite enum types are supported).",
                );
            }

            throw new ParseException(
                $this->nodeSpan($located, $typeNode),
                "Unsupported contract {$subject} type {$resolved}; only int, bool and finite enum types are supported.",
            );
        }

        throw new ParseException($fallbackSpan, "Contract {$subject} must have a declared int, bool or finite enum type; union, nullable, missing and other types are not supported.");
    }

    /**
     * @return list<ContractClause>
     */
    private function pestClauses(
        LocatedMethod $located,
        string $requestedClass,
        string $declaringClass,
        VariableEnvironment $requiresEnvironment,
        VariableEnvironment $ensuresEnvironment,
        ContractExpressionContext $requiresContext,
        ContractExpressionContext $ensuresContext,
    ): array {
        $keys = [[$requestedClass, $located->source->methodName]];

        if (strcasecmp($requestedClass, $declaringClass) !== 0) {
            $keys[] = [$declaringClass, $located->source->methodName];
        }

        $declarations = [];

        foreach ($keys as [$class, $method]) {
            foreach ($this->registry->declarationsFor($class, $method) as $declaration) {
                $declarations[] = $declaration;
            }
        }

        $clauses = [];

        foreach ($declarations as $declaration) {
            $environment = $declaration['kind'] === ContractClauseKind::Requires ? $requiresEnvironment : $ensuresEnvironment;
            $context = $declaration['kind'] === ContractClauseKind::Requires ? $requiresContext : $ensuresContext;
            $parsed = $this->symbolic->parseContractClosure($declaration['closure'], $environment, $context, 'the method contract');
            $expression = $this->requireBoolean($parsed->expression);
            $span = $expression->span() ?? $located->source->span;
            $clauses[] = new ContractClause($declaration['kind'], $expression, $span, ContractSource::Pest);
        }

        return $clauses;
    }

    /**
     * @return list<ContractClause>
     */
    private function attributeClauses(
        LocatedMethod $located,
        VariableEnvironment $requiresEnvironment,
        VariableEnvironment $ensuresEnvironment,
        ContractExpressionContext $requiresContext,
        ContractExpressionContext $ensuresContext,
    ): array {
        $clauses = [];

        foreach ($located->methodNode->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $kind = $this->attributeKind($attribute);

                if ($kind === null) {
                    continue;
                }

                [$rawExpression, $contentStartOffset, $attributeSpan] = $this->attributeString($attribute, $located);
                $environment = $kind === ContractClauseKind::Requires ? $requiresEnvironment : $ensuresEnvironment;
                $context = $kind === ContractClauseKind::Requires ? $requiresContext : $ensuresContext;
                $expression = $this->attributeExpressions->parseString(
                    $rawExpression,
                    $environment,
                    $located->file,
                    $located->sourceCode,
                    $contentStartOffset,
                    $context,
                );
                $expression = $this->requireBoolean($expression, $attributeSpan);
                $span = $expression->span() ?? $attributeSpan;
                $clauses[] = new ContractClause($kind, $expression, $span, ContractSource::Attribute);
            }
        }

        return $clauses;
    }

    private function attributeKind(Attribute $attribute): ?ContractClauseKind
    {
        $name = ltrim($attribute->name->toString(), '\\');

        if (strcasecmp($name, Requires::class) === 0) {
            return ContractClauseKind::Requires;
        }

        if (strcasecmp($name, Ensures::class) === 0) {
            return ContractClauseKind::Ensures;
        }

        return null;
    }

    /**
     * @return array{string, int, SourceSpan}
     */
    private function attributeString(Attribute $attribute, LocatedMethod $located): array
    {
        $attributeSpan = $this->nodeSpan($located, $attribute);

        if (count($attribute->args) !== 1) {
            throw new ParseException($attributeSpan, 'Contract attributes require exactly one condition string argument.');
        }

        $argument = $attribute->args[0];

        if ($argument->name !== null && $argument->name->toString() !== 'condition') {
            throw new ParseException($attributeSpan, 'Contract attribute argument must be named "condition" or positional.');
        }

        if ($argument->byRef || $argument->unpack || ! $argument->value instanceof Scalar\String_) {
            throw new ParseException($attributeSpan, 'Contract attribute condition must be a plain string literal.');
        }

        $stringNode = $argument->value;
        $valueSpan = $this->nodeSpan($located, $stringNode);
        $start = $stringNode->getStartFilePos();
        $end = $stringNode->getEndFilePos();
        $raw = substr($located->sourceCode, $start, $end - $start + 1);
        $quote = $raw[0] ?? '';
        $rawContent = strlen($raw) >= 2 ? substr($raw, 1, -1) : '';

        if (($quote !== "'" && $quote !== '"') || ($raw[strlen($raw) - 1] ?? '') !== $quote || $rawContent !== $stringNode->value) {
            throw new ParseException($valueSpan, 'Contract attribute expression must be a plain string literal without escapes or interpolation.');
        }

        return [$rawContent, $start + 1, $valueSpan];
    }

    private function requireBoolean(Expression $expression, ?SourceSpan $fallbackSpan = null): Expression
    {
        if ($expression->type() !== ExpressionType::Boolean) {
            throw new ParseException(
                $expression->span() ?? $fallbackSpan,
                'Contract clause must evaluate to a Boolean expression.',
            );
        }

        return $expression;
    }

    /**
     * Collapses identical clauses within one declaration source while keeping
     * the first source span in declaration order. Duplicate constraints are
     * semantically redundant and must not look like a conflict against a
     * single equivalent declaration from the other source.
     *
     * @param  list<ContractClause>  $clauses
     * @return list<ContractClause>
     */
    private function uniqueClauses(array $clauses): array
    {
        $unique = [];
        $seen = [];

        foreach ($clauses as $clause) {
            $key = $clause->kind->value . '|' . $clause->canonical();

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $unique[] = $clause;
        }

        return $unique;
    }

    /**
     * @param  list<ContractClause>  $clauses
     * @return list<string>
     */
    private function canonicalList(array $clauses): array
    {
        $canonical = array_map(static fn(ContractClause $clause): string => $clause->canonical(), $clauses);
        sort($canonical, SORT_STRING);

        return $canonical;
    }

    private function nodeSpan(LocatedMethod $located, \PhpParser\Node $node): SourceSpan
    {
        return SourceSpan::fromOffsets(
            $located->file,
            $located->sourceCode,
            $node->getStartFilePos(),
            $node->getEndFilePos(),
        );
    }
}
