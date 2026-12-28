<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Domain\ClassSourceLocator;
use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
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
        private readonly ?ValueObjectMappingRegistry $mappings = null,
    ) {
        $this->registry = $registry ?? ContractRegistry::default();
    }


    public function mappings(): ?ValueObjectMappingRegistry
    {
        return $this->mappings;
    }

    public function discover(string $class, string $method): MethodContract
    {
        $located = $this->locator->locate($class, $method);
        $source = $located->source;
        $requestedClass = ltrim($class, '\\');

        $mappings = $this->mappings ?? new ValueObjectMappingRegistry();
        $contractClass = $source->className;
        $classNodeName = $located->classNode->namespacedName?->toString() ?? $contractClass;
        $classNameResolver = $this->classNameResolver($located, $classNodeName, $contractClass);
        $receiverParameter = $this->registry->receiverFor($requestedClass, $source->methodName)
            ?? $this->registry->receiverFor($contractClass, $source->methodName);
        $methodSpan = $this->nodeSpan($located, $located->methodNode);

        if ($receiverParameter !== null) {
            if ($located->methodNode->isStatic()) {
                throw new ParseException(
                    $methodSpan,
                    "Contract receiver parameter \${$receiverParameter} cannot be used: static method {$contractClass}::{$source->methodName}() has no receiver object (\$this is not available in static methods).",
                );
            }

            foreach ($located->methodNode->getParams() as $param) {
                if ($param->var instanceof \PhpParser\Node\Expr\Variable
                    && is_string($param->var->name)
                    && $param->var->name === $receiverParameter) {
                    throw new ParseException(
                        $this->nodeSpan($located, $param),
                        "Contract receiver parameter \${$receiverParameter} collides with a method parameter of {$contractClass}::{$source->methodName}(); choose another receiver name with receiver().",
                    );
                }
            }
        }

        $isConstructor = strcasecmp($source->methodName, '__construct') === 0;
        [$parameters, $parameterBindings] = $this->resolveParameters($located, $mappings, $contractClass);
        $result = $this->resolveResult($located, $mappings, $contractClass, $isConstructor);
        $requiresEnvironment = new VariableEnvironment($parameterBindings);
        $ensuresEnvironment = new VariableEnvironment($parameterBindings);
        $requiresContext = new ContractExpressionContext(
            kind: ContractClauseKind::Requires,
            methodName: $source->methodName,
            parameters: $parameterBindings,
            resultType: $result->type,
            isStatic: $located->methodNode->isStatic(),
            resultEnumClass: $result->enumClass,
            resultValueObjectClass: $result->valueObjectClass,
            mappings: $mappings,
            classNameResolver: $classNameResolver,
            contractClass: $contractClass,
            contractIsEnum: enum_exists($contractClass),
            constantClass: $contractClass,
        );
        $ensuresContext = new ContractExpressionContext(
            kind: ContractClauseKind::Ensures,
            methodName: $source->methodName,
            parameters: $parameterBindings,
            resultType: $result->type,
            isStatic: $located->methodNode->isStatic(),
            resultEnumClass: $result->enumClass,
            resultValueObjectClass: $result->valueObjectClass,
            mappings: $mappings,
            classNameResolver: $classNameResolver,
            contractClass: $contractClass,
            contractIsEnum: enum_exists($contractClass),
            constantClass: $contractClass,
        );

        $pestClauses = $this->uniqueClauses($this->pestClauses(
            $located,
            $requestedClass,
            $source->className,
            $requiresEnvironment,
            $ensuresEnvironment,
            $requiresContext,
            $ensuresContext,
            $receiverParameter,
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

        $invariants = $located->methodNode->isStatic()
            ? []
            : (new ClassInvariantDiscovery($mappings))->discover($contractClass);

        return new MethodContract(
            source: $source,
            parameters: $parameters,
            result: $result,
            requires: $requires,
            ensures: $ensures,
            sources: $sources,
            methodIsStatic: $located->methodNode->isStatic(),
            isConstructor: $isConstructor,
            invariants: $invariants,
        );
    }

    /**
     * @return \Closure(string): string
     */
    private function classNameResolver(LocatedMethod $located, string $declarationClass, string $contractClass): \Closure
    {
        $imports = (new ClassSourceLocator())->importsFromStatements($located->statements, $located->classNode);

        $position = strrpos($declarationClass, '\\');
        $namespace = $position === false ? '' : substr($declarationClass, 0, $position);

        return static function (string $raw) use ($imports, $namespace, $contractClass): string {
            $raw = trim($raw);

            if (str_starts_with($raw, '\\')) {
                return ltrim($raw, '\\');
            }

            if (strcasecmp($raw, 'self') === 0 || strcasecmp($raw, 'static') === 0) {
                return $contractClass;
            }

            $parts = explode('\\', $raw, 2);
            $first = strtolower($parts[0]);
            $rest = $parts[1] ?? null;

            if (isset($imports[$first])) {
                return $imports[$first] . ($rest !== null ? '\\' . $rest : '');
            }

            return $namespace === '' ? $raw : $namespace . '\\' . $raw;
        };
    }

    /**
     * @return array{list<ContractParameter>, list<VariableBinding>}
     */
    private function resolveParameters(LocatedMethod $located, ValueObjectMappingRegistry $mappings, string $contractClass): array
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

            [$type, $enumClass, $valueObjectClass] = $this->resolveType($located, $param->type, $paramSpan, "parameter \${$name}", $mappings, $contractClass);
            $parameters[] = new ContractParameter($name, $type, $paramSpan, $enumClass, $valueObjectClass);
            $bindings[] = new VariableBinding($name, $type, $paramSpan, $enumClass, $valueObjectClass);
        }

        return [$parameters, $bindings];
    }

    private function resolveResult(LocatedMethod $located, ValueObjectMappingRegistry $mappings, string $contractClass, bool $isConstructor = false): ContractResult
    {
        $methodSpan = $this->nodeSpan($located, $located->methodNode);

        if ($isConstructor) {
            if ($located->methodNode->returnType !== null) {
                throw new ParseException($this->nodeSpan($located, $located->methodNode->returnType), 'A constructor cannot declare a return type.');
            }

            $resolvedClass = class_exists($contractClass)
                ? (new \ReflectionClass($contractClass))->getName()
                : $contractClass;
            $mapping = $mappings->mapping($resolvedClass);

            return new ContractResult(
                ExpressionType::ValueObject,
                $methodSpan,
                null,
                $mapping !== null ? $mapping->class : $resolvedClass,
            );
        }

        [$type, $enumClass, $valueObjectClass] = $this->resolveType($located, $located->methodNode->returnType, $methodSpan, 'return value', $mappings, $contractClass);
        $returnType = $located->methodNode->returnType;
        $span = $returnType !== null ? $this->nodeSpan($located, $returnType) : $methodSpan;

        return new ContractResult($type, $span, $enumClass, $valueObjectClass);
    }

    /**
     * @return array{ExpressionType, ?string, ?string}
     */
    private function resolveType(
        LocatedMethod $located,
        mixed $typeNode,
        SourceSpan $fallbackSpan,
        string $subject,
        ValueObjectMappingRegistry $mappings,
        string $contractClass,
    ): array {
        if ($typeNode instanceof Identifier) {
            $label = $typeNode->toString();

            if ($label === 'int') {
                return [ExpressionType::Integer, null, null];
            }

            if ($label === 'bool') {
                return [ExpressionType::Boolean, null, null];
            }

            if (strcasecmp($label, 'self') === 0 || strcasecmp($label, 'static') === 0) {
                return $this->resolveSelfType($located, $typeNode, $subject, $contractClass, strtolower($label), $mappings);
            }

            throw new ParseException(
                $this->nodeSpan($located, $typeNode),
                "Unsupported contract {$subject} type {$label}; only int, bool and finite enum types are supported without an explicit mapping (mapped value objects use a class type).",
            );
        }

        if ($typeNode instanceof Name) {
            $raw = $typeNode->toString();
            $lower = strtolower($raw);

            if ($lower === 'self' || $lower === 'static') {
                return $this->resolveSelfType($located, $typeNode, $subject, $contractClass, $lower, $mappings);
            }

            $resolved = ltrim($raw, '\\');

            if (enum_exists($resolved)) {
                $enum = FiniteEnum::fromClass($resolved);

                return [ExpressionType::Enum, $enum->class, null];
            }

            if (class_exists($resolved)) {
                $mapping = $mappings->mapping($resolved);

                if ($mapping === null) {
                    throw new ParseException(
                        $this->nodeSpan($located, $typeNode),
                        "Unsupported contract {$subject} type {$resolved}; value-object contract types require an explicit ValueObjectMapping registered with the checker/discovery (only int, bool and finite enum types are supported without mappings).",
                    );
                }

                return [ExpressionType::ValueObject, null, $mapping->class];
            }

            throw new ParseException(
                $this->nodeSpan($located, $typeNode),
                "Unsupported contract {$subject} type {$resolved}; only int, bool and finite enum types are supported (or explicitly mapped value objects).",
            );
        }

        throw new ParseException($fallbackSpan, "Contract {$subject} must have a declared int, bool, finite enum or mapped value-object type; union, nullable, missing and other types are not supported.");
    }

    /**
     * @return array{ExpressionType, ?string, ?string}
     */
    private function resolveSelfType(
        LocatedMethod $located,
        \PhpParser\Node $typeNode,
        string $subject,
        string $contractClass,
        string $keyword,
        ValueObjectMappingRegistry $mappings,
    ): array {
        if ($keyword === 'static' && str_starts_with($subject, 'parameter ')) {
            throw new ParseException(
                $this->nodeSpan($located, $typeNode),
                "Unsupported contract {$subject} type static; static is supported only as a return type and means the class whose object was called, use self for parameters.",
            );
        }

        if (enum_exists($contractClass)) {
            return [ExpressionType::Enum, FiniteEnum::fromClass($contractClass)->class, null];
        }

        if (class_exists($contractClass)) {
            $mapping = $mappings->mapping($contractClass);
            $valueObjectClass = $mapping !== null
                ? $mapping->class
                : (new \ReflectionClass($contractClass))->getName();

            return [ExpressionType::ValueObject, null, $valueObjectClass];
        }

        throw new ParseException(
            $this->nodeSpan($located, $typeNode),
            "Contract {$subject} type {$keyword} refers to {$contractClass}, which is not a declared class or enum.",
        );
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
        ?string $receiverParameter = null,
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
            $parsed = $this->symbolic->parseContractClosure($declaration['closure'], $environment, $context, 'the method contract', $receiverParameter);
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
