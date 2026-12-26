<?php

declare(strict_types=1);

namespace Pest\Formal\Domain\Contract;

use Pest\Formal\Contract\ContractCallNotation;
use Pest\Formal\Contract\ContractClauseKind;
use Pest\Formal\Contract\ContractMemberResolver;
use Pest\Formal\Contract\Ensures;
use Pest\Formal\Contract\InvariantSourceCollector;
use Pest\Formal\Contract\Requires;
use Pest\Formal\Domain\ClassSourceLocator;
use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Domain\LocatedClass;
use Pest\Formal\Domain\ValueObjectMappingRegistry;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Expression\SourceSpan;
use PhpParser\Error as PhpParserError;
use PhpParser\Node;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Match_ as MatchExpr;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PhpParser\ParserFactory;

/**
 * Shared domain-contract name and type resolver. The Pest validation adapter
 * and the optional PHPStan rule both call this class so misspelled fields,
 * stale enum cases and incompatible operand types produce the same
 * source-located diagnostics.
  * @api
  */
final class DomainContractResolver
{
    private const string EXPRESSION_PREFIX = '<?php return ';

    private readonly ValueObjectMappingRegistry $registry;

    public function __construct(
        ?ValueObjectMappingRegistry $registry = null,
        private readonly ClassSourceLocator $locator = new ClassSourceLocator(),
    ) {
        $this->registry = $registry ?? new ValueObjectMappingRegistry();
    }

    public function validateMethod(string $class, string $method, bool $includeClassInvariants = true): DomainContractReport
    {
        $located = $this->locator->locate($class);
        $methodNode = $this->findMethodNode($located, $method);

        if (! $methodNode instanceof ClassMethod) {
            $methodLocated = $this->locator->locateMethodDeclaration($class, $method);

            if ($methodLocated !== null) {
                $located = $methodLocated;
                $methodNode = $this->findMethodNode($located, $method);
            }
        }

        if (! $methodNode instanceof ClassMethod) {
            $missingDiagnostics = [new DomainDiagnostic(
                'unknown_method',
                "Method {$class}::{$method} was not found in {$located->file}.",
                $located->span,
            )];

            if ($includeClassInvariants) {
                $invariantReport = $this->validateInvariants($class);
                $missingDiagnostics = [...$missingDiagnostics, ...$invariantReport->diagnostics];
            }

            return new DomainContractReport(
                class: $class,
                method: $method,
                diagnostics: $missingDiagnostics,
            );
        }

        $isConstructor = strcasecmp($methodNode->name->toString(), '__construct') === 0;
        $diagnostics = [];
        $parameters = [];
        $variables = [];
        $orderedParameterTypes = [];

        foreach ($methodNode->getParams() as $param) {
            $paramSpan = $this->locator->nodeSpan($located, $param);

            if (! $param->var instanceof Variable || ! is_string($param->var->name)) {
                $orderedParameterTypes[] = null;
                $diagnostics[] = new DomainDiagnostic(
                    'unsupported_signature',
                    'Only simple named parameters are supported by domain contracts.',
                    $paramSpan,
                );

                continue;
            }

            $name = $param->var->name;

            if ($param->byRef || $param->variadic) {
                $diagnostics[] = new DomainDiagnostic(
                    'unsupported_signature',
                    "Parameter \${$name} must not be a reference or variadic.",
                    $paramSpan,
                );
            }

            if ($param->type === null) {
                $orderedParameterTypes[] = null;
                $diagnostics[] = new DomainDiagnostic(
                    'unsupported_type',
                    "Parameter \${$name} must have an explicit int, bool, finite enum or mapped value-object type.",
                    $paramSpan,
                );

                continue;
            }

            $type = $this->resolveTypeNode($located, $param->type, $paramSpan, "parameter \${$name}", $diagnostics, 'parameter');
            $orderedParameterTypes[] = $type;

            if ($type !== null) {
                $parameters[$name] = $type;
                $variables[$name] = $type;
            }
        }

        $methodSpan = $this->locator->nodeSpan($located, $methodNode);
        $resultType = null;

        if ($isConstructor) {
            if ($methodNode->returnType !== null) {
                $diagnostics[] = new DomainDiagnostic(
                    'unsupported_type',
                    "Constructor {$class}::__construct() must not declare a return type.",
                    $this->locator->nodeSpan($located, $methodNode->returnType),
                );
            }
        } elseif ($methodNode->returnType === null) {
            $diagnostics[] = new DomainDiagnostic(
                'unsupported_type',
                "Method {$class}::{$method} must declare an explicit return type for domain contract validation.",
                $methodSpan,
            );
        } else {
            $returnSpan = $this->locator->nodeSpan($located, $methodNode->returnType);
            $resultType = $this->resolveTypeNode($located, $methodNode->returnType, $returnSpan, 'result', $diagnostics, 'result');
        }

        $requiresVariables = $variables;
        $ensuresVariables = $variables;
        $parameterNames = [];

        foreach ($methodNode->getParams() as $param) {
            if ($param->var instanceof Variable && is_string($param->var->name)) {
                $parameterNames[] = $param->var->name;
            }
        }

        $clauseCount = 0;

        foreach ($methodNode->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $name = ltrim($attribute->name->toString(), '\\');
                $kind = match (true) {
                    strcasecmp($name, Requires::class) === 0 => 'requires',
                    strcasecmp($name, Ensures::class) === 0 => 'ensures',
                    default => null,
                };

                if ($kind === null) {
                    continue;
                }

                $clauseCount++;
                $extracted = $this->attributeString($attribute, $located, $diagnostics);

                if ($extracted === null) {
                    continue;
                }

                [$expression, $contentStartOffset, $valueSpan] = $extracted;
                $parser = (new ParserFactory())->createForNewestSupportedVersion();

                try {
                    $statements = $parser->parse(self::EXPRESSION_PREFIX . $expression . ';');
                } catch (PhpParserError $error) {
                    $diagnostics[] = new DomainDiagnostic(
                        'invalid_expression',
                        'Unable to parse contract expression: ' . $error->getRawMessage(),
                        $valueSpan,
                    );

                    continue;
                }

                if ($statements === null || count($statements) !== 1 || ! $statements[0] instanceof Return_ || $statements[0]->expr === null) {
                    $diagnostics[] = new DomainDiagnostic(
                        'invalid_expression',
                        'Contract expression must be a single PHP expression.',
                        $valueSpan,
                    );

                    continue;
                }

                $expressionNode = $statements[0]->expr;
                $environment = $kind === 'requires' ? $requiresVariables : $ensuresVariables;
                $callContext = new DomainContractCallContext(
                    kind: $kind === 'requires' ? ContractClauseKind::Requires : ContractClauseKind::Ensures,
                    methodName: $methodNode->name->toString(),
                    parameterNames: $parameterNames,
                    resultType: $resultType,
                    parameterTypes: $orderedParameterTypes,
                    isStatic: $methodNode->isStatic(),
                    contractClass: $located->class,
                    contractIsEnum: enum_exists($located->class),
                    constantClass: $located->class,
                );
                $before = count($diagnostics);
                $type = $this->resolveExpression(
                    $expressionNode,
                    $environment,
                    $located,
                    $contentStartOffset,
                    strlen(self::EXPRESSION_PREFIX),
                    $diagnostics,
                    $callContext,
                );

                if (count($diagnostics) === $before) {
                    if ($type === null) {
                        $diagnostics[] = new DomainDiagnostic(
                            'invalid_clause_type',
                            "Contract {$kind} clause did not resolve to a Boolean expression.",
                            $this->expressionSpan($expressionNode, $located, $contentStartOffset, strlen(self::EXPRESSION_PREFIX)),
                        );
                    } elseif (! $type->equals(ResolvedType::boolean())) {
                        $diagnostics[] = new DomainDiagnostic(
                            'non_boolean_clause',
                            "Contract {$kind} clause must evaluate to a Boolean expression; got {$type->describe()}.",
                            $this->expressionSpan($expressionNode, $located, $contentStartOffset, strlen(self::EXPRESSION_PREFIX)),
                        );
                    }
                }
            }
        }

        if ($includeClassInvariants) {
            $invariantReport = $this->validateInvariants($class);

            if (! $invariantReport->isValid()) {
                $diagnostics = [...$diagnostics, ...$invariantReport->diagnostics];
            }
        }

        return new DomainContractReport(
            class: $located->class,
            method: $methodNode->name->toString(),
            diagnostics: $diagnostics,
            parameters: $parameters,
            result: $resultType,
            clauseCount: $clauseCount,
        );
    }

    public function validateInvariants(string $class): DomainContractReport
    {
        $target = ltrim(trim($class), '\\');
        $normalized = class_exists($target) || enum_exists($target) || interface_exists($target)
            ? (new \ReflectionClass($target))->getName()
            : $target;

        try {
            $declarations = (new InvariantSourceCollector($this->locator))->collect($normalized);
        } catch (ParseException $exception) {
            $message = $exception->reason;
            $code = str_contains($message, 'enum')
                ? 'invariant_on_enum'
                : (str_contains($message, 'interface') ? 'invariant_on_interface' : 'invalid_invariant');

            return new DomainContractReport(
                class: $normalized,
                method: '__invariant',
                diagnostics: [new DomainDiagnostic(
                    $code,
                    $message,
                    $exception->span ?? new SourceSpan($normalized, 1, 1, 1, 1),
                )],
            );
        } catch (\InvalidArgumentException $exception) {
            return new DomainContractReport(
                class: $normalized,
                method: '__invariant',
                diagnostics: [new DomainDiagnostic(
                    'unknown_class',
                    $exception->getMessage(),
                    new SourceSpan($normalized, 1, 1, 1, 1),
                )],
            );
        }

        $diagnostics = [];
        $clauseCount = 0;

        foreach ($declarations as $declaration) {
            $attribute = $declaration['attribute'];
            $located = $declaration['located'];
            $extracted = $this->attributeString($attribute, $located, $diagnostics);

            if ($extracted === null) {
                continue;
            }

            $clauseCount++;
            [$expression, $contentStartOffset, $valueSpan] = $extracted;
            $parser = (new ParserFactory())->createForNewestSupportedVersion();

            try {
                $statements = $parser->parse(self::EXPRESSION_PREFIX . $expression . ';');
            } catch (PhpParserError $error) {
                $diagnostics[] = new DomainDiagnostic(
                    'invalid_expression',
                    'Unable to parse invariant expression: ' . $error->getRawMessage(),
                    $valueSpan,
                );

                continue;
            }

            if ($statements === null || count($statements) !== 1 || ! $statements[0] instanceof Return_ || $statements[0]->expr === null) {
                $diagnostics[] = new DomainDiagnostic(
                    'invalid_expression',
                    'Invariant expression must be a single PHP expression.',
                    $valueSpan,
                );

                continue;
            }

            $expressionNode = $statements[0]->expr;
            $callContext = new DomainContractCallContext(
                kind: ContractClauseKind::Invariant,
                methodName: '__invariant',
                parameterNames: [],
                resultType: null,
                parameterTypes: [],
                isStatic: false,
                contractClass: $declaration['receiver'],
                contractIsEnum: false,
                constantClass: $declaration['constantClass'],
            );
            $before = count($diagnostics);
            $type = $this->resolveExpression(
                $expressionNode,
                [],
                $located,
                $contentStartOffset,
                strlen(self::EXPRESSION_PREFIX),
                $diagnostics,
                $callContext,
            );

            if (count($diagnostics) === $before) {
                if ($type === null) {
                    $diagnostics[] = new DomainDiagnostic(
                        'invalid_clause_type',
                        'Invariant clause did not resolve to a Boolean expression.',
                        $this->expressionSpan($expressionNode, $located, $contentStartOffset, strlen(self::EXPRESSION_PREFIX)),
                    );
                } elseif (! $type->equals(ResolvedType::boolean())) {
                    $diagnostics[] = new DomainDiagnostic(
                        'non_boolean_clause',
                        "Invariant clause must evaluate to a Boolean expression; got {$type->describe()}.",
                        $this->expressionSpan($expressionNode, $located, $contentStartOffset, strlen(self::EXPRESSION_PREFIX)),
                    );
                }
            }
        }

        return new DomainContractReport(
            class: $normalized,
            method: '__invariant',
            diagnostics: $diagnostics,
            clauseCount: $clauseCount,
        );
    }

    private function findMethodNode(LocatedClass $located, string $method): ?ClassMethod
    {
        foreach ($located->classNode->getMethods() as $candidate) {
            if (strcasecmp($candidate->name->toString(), $method) === 0) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  list<DomainDiagnostic>  $diagnostics
     */
    private function resolveTypeNode(
        LocatedClass $located,
        Node $typeNode,
        SourceSpan $fallbackSpan,
        string $subject,
        array &$diagnostics,
        string $kind = 'type',
    ): ?ResolvedType {
        $span = $this->locator->nodeSpan($located, $typeNode);
        $selfType = false;
        $isStaticKeyword = false;

        if ($typeNode instanceof Identifier) {
            $label = strtolower($typeNode->toString());

            if ($label === 'int') {
                return ResolvedType::integer();
            }

            if ($label === 'bool') {
                return ResolvedType::boolean();
            }

            if ($label === 'self' || $label === 'static') {
                $resolved = $located->class;
                $selfType = true;
                $isStaticKeyword = $label === 'static';
            } else {
                $diagnostics[] = new DomainDiagnostic(
                    'unsupported_type',
                    "Contract {$subject} type {$typeNode->toString()} is unsupported; only int, bool, finite enums and explicitly mapped value objects are allowed.",
                    $span,
                );

                return null;
            }
        } elseif ($typeNode instanceof Name) {
            $raw = $typeNode->toString();
            $lower = strtolower($raw);
            $isSelfKeyword = $lower === 'self' || $lower === 'static';
            $isStaticKeyword = $lower === 'static';
            $selfType = $isSelfKeyword;
            $resolved = $isSelfKeyword
                ? $located->class
                : ($typeNode instanceof \PhpParser\Node\Name\FullyQualified
                    ? ltrim($raw, '\\')
                    : $this->resolveClassName($raw, $located));
        } else {
            $diagnostics[] = new DomainDiagnostic(
                'unsupported_type',
                "Contract {$subject} type must be a simple non-nullable int, bool, finite enum or explicitly mapped value-object type.",
                $fallbackSpan,
            );

            return null;
        }

        if ($isStaticKeyword && $kind === 'parameter') {
            $diagnostics[] = new DomainDiagnostic(
                'unsupported_type',
                "Contract {$subject} type static is unsupported; static is supported only as a return type and means the class whose object was called, use self for parameters.",
                $span,
            );

            return null;
        }

        if ($selfType && enum_exists($located->class)) {
            return ResolvedType::enum(FiniteEnum::fromClass($located->class)->class);
        }

        if (enum_exists($resolved)) {
            $enum = FiniteEnum::fromClass($resolved);

            return ResolvedType::enum($enum->class);
        }

        if (class_exists($resolved)) {
            $mapping = $this->registry->mapping($resolved);

            if ($mapping === null) {
                if ($selfType) {
                    $reflection = new \ReflectionClass($resolved);

                    return ResolvedType::valueObject($reflection->getName());
                }

                $diagnostics[] = new DomainDiagnostic(
                    'unmapped_value_object',
                    "Type {$resolved} for {$subject} is not explicitly mapped; register a value-object mapping before validating domain contracts.",
                    $span,
                );

                return null;
            }

            return ResolvedType::valueObject($mapping->class);
        }

        $diagnostics[] = new DomainDiagnostic(
            'unknown_type',
            "Unknown contract {$subject} type {$resolved}.",
            $span,
        );

        return null;
    }

    /**
     * @return array{string, int, SourceSpan}|null
     * @param  list<DomainDiagnostic>  $diagnostics
     */
    private function attributeString(Attribute $attribute, LocatedClass $located, array &$diagnostics): ?array
    {
        $attributeSpan = $this->locator->nodeSpan($located, $attribute);

        if (count($attribute->args) !== 1) {
            $diagnostics[] = new DomainDiagnostic(
                'invalid_attribute',
                'Contract attributes require exactly one condition string argument.',
                $attributeSpan,
            );

            return null;
        }

        $argument = $attribute->args[0];

        if ($argument->name !== null && $argument->name->toString() !== 'condition') {
            $diagnostics[] = new DomainDiagnostic(
                'invalid_attribute',
                'Contract attribute argument must be named "condition" or positional.',
                $attributeSpan,
            );

            return null;
        }

        if ($argument->byRef || $argument->unpack || ! $argument->value instanceof Scalar\String_) {
            $diagnostics[] = new DomainDiagnostic(
                'invalid_attribute',
                'Contract attribute condition must be a plain string literal.',
                $attributeSpan,
            );

            return null;
        }

        $stringNode = $argument->value;
        $start = $stringNode->getStartFilePos();
        $end = $stringNode->getEndFilePos();
        $raw = substr($located->source, $start, $end - $start + 1);
        $quote = $raw[0] ?? '';
        $rawContent = strlen($raw) >= 2 ? substr($raw, 1, -1) : '';

        if (($quote !== "'" && $quote !== '"') || ($raw[strlen($raw) - 1] ?? '') !== $quote || $rawContent !== $stringNode->value) {
            $diagnostics[] = new DomainDiagnostic(
                'invalid_attribute',
                'Contract attribute expression must be a plain string literal without escapes or interpolation.',
                $this->locator->nodeSpan($located, $stringNode),
            );

            return null;
        }

        return [$rawContent, $start + 1, $this->locator->nodeSpan($located, $stringNode)];
    }

    /**
     * @param  array<string, ResolvedType>  $variables
     * @param  list<DomainDiagnostic>  $diagnostics
     */
    private function resolveExpression(
        Expr $expression,
        array $variables,
        LocatedClass $located,
        int $baseOffset,
        int $prefixLength,
        array &$diagnostics,
        DomainContractCallContext $callContext,
    ): ?ResolvedType {
        $span = $this->expressionSpan($expression, $located, $baseOffset, $prefixLength);

        if ($expression instanceof Variable) {
            if (! is_string($expression->name)) {
                $diagnostics[] = new DomainDiagnostic('unsupported_expression', 'Variable variables are not supported in domain contracts.', $span);

                return null;
            }

            if ($expression->name === 'this') {
                if ($callContext->kind === ContractClauseKind::Requires && $callContext->isConstructor()) {
                    $diagnostics[] = new DomainDiagnostic(
                        'constructor_requires_receiver',
                        "\$this is not available in Requires of constructor {$callContext->contractClass}::__construct(): constructor Requires is a condition on the arguments; use parameters only, and state properties of every object in #[Invariant] or Ensures.",
                        $span,
                    );

                    return null;
                }

                if ($callContext->isStatic) {
                    $diagnostics[] = new DomainDiagnostic(
                        'static_receiver',
                        "\$this is not available in static method {$callContext->contractClass}::{$callContext->methodName}(); static methods have no receiver object.",
                        $span,
                    );

                    return null;
                }

                if ($callContext->contractClass === '') {
                    $diagnostics[] = new DomainDiagnostic(
                        'static_receiver',
                        '$this is only supported in a contract on a class or enum method.',
                        $span,
                    );

                    return null;
                }

                return $callContext->contractIsEnum || enum_exists($callContext->contractClass)
                    ? ResolvedType::enum(FiniteEnum::fromClass($callContext->contractClass)->class)
                    : ResolvedType::valueObject($callContext->contractClass);
            }

            if (! array_key_exists($expression->name, $variables)) {
                $diagnostics[] = new DomainDiagnostic(
                    'unknown_variable',
                    $callContext->isInvariant()
                        ? "Unknown contract variable \${$expression->name}: an invariant has no parameters; it may read \$this->field, class constants and enum cases only."
                        : "Unknown contract variable \${$expression->name}; available variables: " . ($variables === [] ? '(none)' : implode(', ', array_keys($variables))) . '.',
                    $span,
                );

                return null;
            }

            return $variables[$expression->name];
        }

        if ($expression instanceof ClassConstFetch) {
            if (! $expression->class instanceof Name || ! $expression->name instanceof Identifier) {
                $diagnostics[] = new DomainDiagnostic('unsupported_expression', 'Class constants and enum cases require a named class or self/static and a constant name.', $span);

                return null;
            }

            if ($expression->name->toString() === 'class') {
                $diagnostics[] = new DomainDiagnostic(
                    'unsupported_constant',
                    'ClassName::class is not a finite enum case or supported constant expression.',
                    $span,
                );

                return null;
            }

            $rawClass = $expression->class->toString();
            $lower = strtolower($rawClass);
            $staticSyntax = false;

            if ($lower === 'self' || $lower === 'static') {
                $class = $callContext->constantClass ?? $callContext->contractClass;
                $staticSyntax = $lower === 'static';
            } else {
                $class = $this->resolveClassName($rawClass, $located);
            }

            $constantName = $expression->name->toString();
            $resolved = ContractMemberResolver::resolveConstant($class, $constantName, $staticSyntax);

            if ($resolved->isError()) {
                $diagnostics[] = new DomainDiagnostic(
                    (string) $resolved->errorCode,
                    (string) $resolved->errorMessage,
                    $span,
                );

                return null;
            }

            return match ($resolved->type) {
                \Pest\Formal\Expression\ExpressionType::Integer => ResolvedType::integer(),
                \Pest\Formal\Expression\ExpressionType::Boolean => ResolvedType::boolean(),
                \Pest\Formal\Expression\ExpressionType::Enum => ResolvedType::enum((string) $resolved->enumClass),
                default => throw new \LogicException('Unexpected constant expression type.'),
            };
        }

        if ($expression instanceof PropertyFetch) {
            if (! $expression->name instanceof Identifier) {
                $diagnostics[] = new DomainDiagnostic('unsupported_expression', 'Dynamic field access is not supported in domain contracts.', $span);

                return null;
            }

            $fieldName = $expression->name->toString();
            $isReceiverThis = $expression->var instanceof Variable && $expression->var->name === 'this';
            $objectType = $this->resolveExpression($expression->var, $variables, $located, $baseOffset, $prefixLength, $diagnostics, $callContext);

            if ($objectType === null) {
                return null;
            }

            if ($isReceiverThis && $objectType->kind === \Pest\Formal\Domain\Contract\ResolvedTypeKind::Enum) {
                $diagnostics[] = new DomainDiagnostic(
                    'invalid_field_access',
                    "Field access ->{$fieldName} is not supported on \$this in enum method {$callContext->contractClass}::{$callContext->methodName}(): \$this is an enum case, not an object with fields.",
                    $span,
                );

                return null;
            }

            if ($objectType->kind !== \Pest\Formal\Domain\Contract\ResolvedTypeKind::ValueObject || $objectType->className === null) {
                $diagnostics[] = new DomainDiagnostic(
                    'invalid_field_access',
                    "Field access ->{$fieldName} requires an explicitly mapped value object; got {$objectType->describe()}.",
                    $span,
                );

                return null;
            }

            $isEnsures = $callContext->kind === ContractClauseKind::Ensures;
            $resolvedField = ContractMemberResolver::resolveField(
                $objectType->className,
                $fieldName,
                $this->registry,
                requireReadonly: $isReceiverThis && $isEnsures && ! $callContext->isConstructor(),
                isReceiver: $isReceiverThis,
                clauseIsEnsures: $isEnsures,
            );

            if ($resolvedField->isError()) {
                $diagnostics[] = new DomainDiagnostic(
                    (string) $resolvedField->errorCode,
                    (string) $resolvedField->errorMessage,
                    in_array($resolvedField->errorCode, ['unknown_field', 'non_readonly_field'], true)
                        ? $this->expressionSpan($expression->name, $located, $baseOffset, $prefixLength)
                        : $span,
                );

                return null;
            }

            return match ($resolvedField->type) {
                \Pest\Formal\Expression\ExpressionType::Integer => ResolvedType::integer(),
                \Pest\Formal\Expression\ExpressionType::Boolean => ResolvedType::boolean(),
                \Pest\Formal\Expression\ExpressionType::Enum => ResolvedType::enum((string) $resolvedField->enumClass),
                \Pest\Formal\Expression\ExpressionType::ValueObject => ResolvedType::valueObject((string) $resolvedField->valueObjectClass),
                default => throw new \LogicException('Unexpected field expression type.'),
            };
        }

        if ($expression instanceof Scalar\Int_) {
            return ResolvedType::integer();
        }

        if ($expression instanceof ConstFetch) {
            $name = $expression->name->toString();

            if ($name === 'true' || $name === 'false') {
                return ResolvedType::boolean();
            }

            $diagnostics[] = new DomainDiagnostic(
                'unsupported_constant',
                "Unsupported constant {$name}; only true and false booleans are supported in domain contracts.",
                $span,
            );

            return null;
        }

        if ($expression instanceof Scalar\String_ || $expression instanceof Scalar\Float_ || $expression instanceof Scalar\InterpolatedString) {
            $diagnostics[] = new DomainDiagnostic(
                'implicit_conversion',
                'String and floating-point literals are not supported in domain contracts; implicit conversions outside explicit field mappings are rejected.',
                $span,
            );

            return null;
        }

        if ($expression instanceof UnaryMinus || $expression instanceof UnaryPlus) {
            $inner = $this->resolveExpression($expression->expr, $variables, $located, $baseOffset, $prefixLength, $diagnostics, $callContext);

            if ($inner === null) {
                return null;
            }

            if ($inner->kind !== \Pest\Formal\Domain\Contract\ResolvedTypeKind::Integer) {
                $diagnostics[] = new DomainDiagnostic(
                    'incompatible_operands',
                    "Unary operator requires an integer operand; got {$inner->describe()} (incompatible operand types).",
                    $span,
                );

                return null;
            }

            return ResolvedType::integer();
        }

        if ($expression instanceof BooleanNot) {
            $diagnostics[] = new DomainDiagnostic(
                'unsupported_operator',
                'Logical negation ! is not supported in domain contracts; use positive Boolean conditions and ===/!== comparisons.',
                $span,
            );

            return null;
        }

        if ($expression instanceof BinaryOp) {
            return $this->resolveBinary($expression, $variables, $located, $baseOffset, $prefixLength, $span, $diagnostics, $callContext);
        }

        if ($expression instanceof MatchExpr) {
            return $this->resolveMatch($expression, $variables, $located, $baseOffset, $prefixLength, $span, $diagnostics, $callContext);
        }

        if ($expression instanceof Expr\Cast) {
            $diagnostics[] = new DomainDiagnostic(
                'implicit_conversion',
                'Casts perform implicit or explicit coercion and are not supported in domain contracts.',
                $span,
            );

            return null;
        }

        if ($expression instanceof Expr\Assign || $expression instanceof Expr\AssignOp || $expression instanceof Expr\AssignRef
            || $expression instanceof Expr\PreInc || $expression instanceof Expr\PostInc
            || $expression instanceof Expr\PreDec || $expression instanceof Expr\PostDec) {
            $diagnostics[] = new DomainDiagnostic('unsupported_mutation', 'Assignments and mutations are not supported in domain contracts.', $span);

            return null;
        }

        if ($expression instanceof Expr\CallLike) {
            return $this->resolveCall($expression, $variables, $located, $baseOffset, $prefixLength, $callContext, $span, $diagnostics);
        }

        if ($expression instanceof Expr\Clone_) {
            $diagnostics[] = new DomainDiagnostic('unsupported_call', 'Cloning and constructor calls are not supported in domain contracts.', $span);

            return null;
        }

        $diagnostics[] = new DomainDiagnostic(
            'unsupported_expression',
            'Unsupported PHP expression ' . get_class($expression) . ' in domain contract.',
            $span,
        );

        return null;
    }

    /**
     * @param  array<string, ResolvedType>  $variables
     * @param  list<DomainDiagnostic>  $diagnostics
     */
    private function resolveBinary(
        BinaryOp $expression,
        array $variables,
        LocatedClass $located,
        int $baseOffset,
        int $prefixLength,
        SourceSpan $span,
        array &$diagnostics,
        DomainContractCallContext $callContext,
    ): ?ResolvedType {
        $sigil = $expression->getOperatorSigil();

        if ($expression instanceof BinaryOp\Equal || $expression instanceof BinaryOp\NotEqual) {
            $diagnostics[] = new DomainDiagnostic(
                'implicit_conversion',
                "Loose comparison {$sigil} performs implicit coercion; use === or !== instead.",
                $span,
            );

            return null;
        }

        if ($expression instanceof BinaryOp\Concat) {
            $diagnostics[] = new DomainDiagnostic(
                'implicit_conversion',
                'String concatenation performs implicit coercion and is not supported in domain contracts.',
                $span,
            );

            return null;
        }

        $left = $this->resolveExpression($expression->left, $variables, $located, $baseOffset, $prefixLength, $diagnostics, $callContext);
        $right = $this->resolveExpression($expression->right, $variables, $located, $baseOffset, $prefixLength, $diagnostics, $callContext);

        if ($left === null || $right === null) {
            return null;
        }

        if ($expression instanceof BinaryOp\Plus || $expression instanceof BinaryOp\Minus) {
            if ($left->kind !== \Pest\Formal\Domain\Contract\ResolvedTypeKind::Integer
                || $right->kind !== \Pest\Formal\Domain\Contract\ResolvedTypeKind::Integer) {
                $diagnostics[] = new DomainDiagnostic(
                    'incompatible_operands',
                    "Operator {$sigil} cannot combine {$left->describe()} and {$right->describe()} (incompatible operand types); no implicit conversion outside explicit mappings.",
                    $span,
                );

                return null;
            }

            return ResolvedType::integer();
        }

        if ($expression instanceof BinaryOp\Mul) {
            if ($left->kind !== \Pest\Formal\Domain\Contract\ResolvedTypeKind::Integer
                || $right->kind !== \Pest\Formal\Domain\Contract\ResolvedTypeKind::Integer) {
                $diagnostics[] = new DomainDiagnostic(
                    'incompatible_operands',
                    "Operator {$sigil} cannot combine {$left->describe()} and {$right->describe()} (incompatible operand types); multiplication requires integer operands.",
                    $span,
                );

                return null;
            }

            if (! $this->isIntegerLiteralNode($expression->left) && ! $this->isIntegerLiteralNode($expression->right)) {
                $diagnostics[] = new DomainDiagnostic(
                    'unsupported_operator',
                    'Multiplication is supported only when one operand is an integer literal constant; variable-times-variable products are not supported in domain contracts.',
                    $span,
                );

                return null;
            }

            return ResolvedType::integer();
        }

        if ($expression instanceof BinaryOp\Smaller
            || $expression instanceof BinaryOp\SmallerOrEqual
            || $expression instanceof BinaryOp\Greater
            || $expression instanceof BinaryOp\GreaterOrEqual) {
            if ($left->kind !== \Pest\Formal\Domain\Contract\ResolvedTypeKind::Integer
                || $right->kind !== \Pest\Formal\Domain\Contract\ResolvedTypeKind::Integer) {
                $diagnostics[] = new DomainDiagnostic(
                    'incompatible_operands',
                    "Operator {$sigil} requires integer operands; cannot combine {$left->describe()} and {$right->describe()} (incompatible operand types).",
                    $span,
                );

                return null;
            }

            return ResolvedType::boolean();
        }

        if ($expression instanceof BinaryOp\Identical || $expression instanceof BinaryOp\NotIdentical) {
            if ($left->kind === \Pest\Formal\Domain\Contract\ResolvedTypeKind::ValueObject
                || $right->kind === \Pest\Formal\Domain\Contract\ResolvedTypeKind::ValueObject) {
                $diagnostics[] = new DomainDiagnostic(
                    'unsupported_operator',
                    "Operator {$sigil} compares PHP object identity, which differs from structural equality for mapped value objects ({$left->describe()} and {$right->describe()}) and is not supported in domain contracts.",
                    $span,
                );

                return null;
            }

            $compatible = false;

            if ($left->kind === $right->kind) {
                if ($left->kind === \Pest\Formal\Domain\Contract\ResolvedTypeKind::Integer
                    || $left->kind === \Pest\Formal\Domain\Contract\ResolvedTypeKind::Boolean) {
                    $compatible = true;
                } elseif ($left->kind === \Pest\Formal\Domain\Contract\ResolvedTypeKind::Enum) {
                    $compatible = strcasecmp((string) $left->className, (string) $right->className) === 0;
                }
            }

            if (! $compatible) {
                $diagnostics[] = new DomainDiagnostic(
                    'incompatible_operands',
                    "Operator {$sigil} cannot combine {$left->describe()} and {$right->describe()} (incompatible operand types).",
                    $span,
                );

                return null;
            }

            return ResolvedType::boolean();
        }

        if ($expression instanceof BinaryOp\BooleanAnd) {
            if ($left->kind !== \Pest\Formal\Domain\Contract\ResolvedTypeKind::Boolean
                || $right->kind !== \Pest\Formal\Domain\Contract\ResolvedTypeKind::Boolean) {
                $diagnostics[] = new DomainDiagnostic(
                    'incompatible_operands',
                    "Operator {$sigil} requires Boolean operands; cannot combine {$left->describe()} and {$right->describe()} (incompatible operand types).",
                    $span,
                );

                return null;
            }

            return ResolvedType::boolean();
        }

        if ($expression instanceof BinaryOp\BooleanOr) {
            $diagnostics[] = new DomainDiagnostic(
                'unsupported_operator',
                'Operator || is not supported in domain contracts; use && for conjunction.',
                $span,
            );

            return null;
        }

        $diagnostics[] = new DomainDiagnostic(
            'unsupported_operator',
            "Operator {$sigil} is not supported in domain contracts.",
            $span,
        );

        return null;
    }

    private function isIntegerLiteralNode(Expr $expression): bool
    {
        if ($expression instanceof Scalar\Int_) {
            return true;
        }

        return ($expression instanceof UnaryMinus || $expression instanceof UnaryPlus)
            && $expression->expr instanceof Scalar\Int_;
    }

    /**
     * @param  array<string, ResolvedType>  $variables
     * @param  list<DomainDiagnostic>  $diagnostics
     */
    private function resolveMatch(
        MatchExpr $expression,
        array $variables,
        LocatedClass $located,
        int $baseOffset,
        int $prefixLength,
        SourceSpan $span,
        array &$diagnostics,
        DomainContractCallContext $callContext,
    ): ?ResolvedType {
        $subject = $this->resolveExpression($expression->cond, $variables, $located, $baseOffset, $prefixLength, $diagnostics, $callContext);

        if ($subject === null) {
            return null;
        }

        if ($subject->kind !== \Pest\Formal\Domain\Contract\ResolvedTypeKind::Enum || $subject->className === null) {
            $diagnostics[] = new DomainDiagnostic(
                'incompatible_operands',
                "Match requires a finite enum subject; got {$subject->describe()} (incompatible operand types).",
                $this->expressionSpan($expression->cond, $located, $baseOffset, $prefixLength),
            );

            return null;
        }

        $enum = FiniteEnum::fromClass($subject->className);

        if ($expression->arms === []) {
            $diagnostics[] = new DomainDiagnostic(
                'empty_match',
                "Match expression on finite enum {$enum->class} must enumerate at least one case arm.",
                $span,
            );

            return null;
        }

        $seen = [];
        $resultType = null;

        foreach ($expression->arms as $arm) {
            $armSpan = $this->expressionSpan($arm, $located, $baseOffset, $prefixLength);

            if ($arm->conds === null) {
                $diagnostics[] = new DomainDiagnostic(
                    'unsupported_match_branch',
                    "Default match branch is unsupported for finite enum {$enum->class}; enumerate every case explicitly.",
                    $armSpan,
                );

                return null;
            }

            foreach ($arm->conds as $condition) {
                $conditionSpan = $this->expressionSpan($condition, $located, $baseOffset, $prefixLength);
                $conditionType = $this->resolveExpression($condition, $variables, $located, $baseOffset, $prefixLength, $diagnostics, $callContext);

                if ($conditionType === null) {
                    return null;
                }

                if ($condition instanceof ClassConstFetch && $condition->name instanceof Identifier) {
                    $caseName = $condition->name->toString();

                    if ($conditionType->kind !== \Pest\Formal\Domain\Contract\ResolvedTypeKind::Enum
                        || strcasecmp((string) $conditionType->className, $enum->class) !== 0) {
                        $diagnostics[] = new DomainDiagnostic(
                            'unsupported_match_branch',
                            "Unsupported match branch for finite enum {$enum->class}; expected a case of {$enum->class}.",
                            $conditionSpan,
                        );

                        continue;
                    }

                    if (isset($seen[$caseName])) {
                        $diagnostics[] = new DomainDiagnostic(
                            'duplicate_match_branch',
                            "Duplicate match branch for {$enum->class}::{$caseName}.",
                            $conditionSpan,
                        );

                        continue;
                    }

                    $seen[$caseName] = true;
                } else {
                    $diagnostics[] = new DomainDiagnostic(
                        'unsupported_match_branch',
                        "Unsupported match branch for finite enum {$enum->class}; expected a case reference of {$enum->class}.",
                        $conditionSpan,
                    );
                }
            }

            $bodyType = $this->resolveExpression($arm->body, $variables, $located, $baseOffset, $prefixLength, $diagnostics, $callContext);

            if ($bodyType === null) {
                return null;
            }

            if ($resultType === null) {
                $resultType = $bodyType;
            } elseif (! $resultType->equals($bodyType)) {
                $diagnostics[] = new DomainDiagnostic(
                    'incompatible_match_result',
                    "All match branches must have the same type; found {$resultType->describe()} and {$bodyType->describe()}.",
                    $this->expressionSpan($arm->body, $located, $baseOffset, $prefixLength),
                );

                return null;
            }
        }

        foreach ($enum->cases as $case) {
            if (! isset($seen[$case->name])) {
                $diagnostics[] = new DomainDiagnostic(
                    'missing_match_case',
                    "Match expression on {$enum->class} is not exhaustive; missing case {$case->describe()}.",
                    $span,
                );
            }
        }

        return $resultType;
    }

    /**
     * @param  array<string, ResolvedType>  $variables
     * @param  list<DomainDiagnostic>  $diagnostics
     */
    private function resolveCall(
        Expr\CallLike $expression,
        array $variables,
        LocatedClass $located,
        int $baseOffset,
        int $prefixLength,
        DomainContractCallContext $callContext,
        SourceSpan $span,
        array &$diagnostics,
    ): ?ResolvedType {
        $problem = ContractCallNotation::diagnose(
            $expression,
            $callContext->kind,
            $callContext->methodName,
            $callContext->parameterNames,
            $callContext->isStatic,
        );

        if ($problem !== null) {
            $diagnostics[] = new DomainDiagnostic('unsupported_call', $problem, $span);

            return null;
        }

        if (ContractCallNotation::isCanonicalResultCall($expression, $callContext->methodName, $callContext->parameterNames, $callContext->isStatic)) {
            return $callContext->resultType;
        }

        $rawArguments = $expression->getRawArgs();
        $expectedCount = count($callContext->parameterNames);

        if (count($rawArguments) !== $expectedCount || count($callContext->parameterTypes) !== $expectedCount) {
            $diagnostics[] = new DomainDiagnostic(
                'unsupported_call',
                sprintf(
                    'Contract Ensures for %s calls %s() with %d argument(s), but %s() expects %d.',
                    $callContext->methodName,
                    $callContext->methodName,
                    count($rawArguments),
                    $callContext->methodName,
                    $expectedCount,
                ),
                $span,
            );

            return null;
        }

        foreach ($rawArguments as $index => $argument) {
            if (! $argument instanceof \PhpParser\Node\Arg
                || $argument->name !== null
                || $argument->byRef
                || $argument->unpack) {
                $diagnostics[] = new DomainDiagnostic(
                    'unsupported_call',
                    sprintf(
                        'Contract Ensures for %s may only call %s() with positional plain arguments.',
                        $callContext->methodName,
                        $callContext->methodName,
                    ),
                    $span,
                );

                return null;
            }

            $argumentSpan = $this->expressionSpan($argument->value, $located, $baseOffset, $prefixLength);
            $argumentType = $this->resolveExpression(
                $argument->value,
                $variables,
                $located,
                $baseOffset,
                $prefixLength,
                $diagnostics,
                $callContext,
            );

            if ($argumentType === null) {
                return null;
            }

            $expected = $callContext->parameterTypes[$index] ?? null;

            if ($expected === null) {
                return null;
            }

            if (! $argumentType->equals($expected)) {
                $diagnostics[] = new DomainDiagnostic(
                    'unsupported_call',
                    sprintf(
                        'Argument %d of %s() call must have type %s; got %s (incompatible operand types).',
                        $index + 1,
                        $callContext->methodName,
                        $expected->describe(),
                        $argumentType->describe(),
                    ),
                    $argumentSpan,
                );

                return null;
            }
        }

        return $callContext->resultType;
    }

    private function resolveClassName(string $raw, LocatedClass $located): string
    {
        $raw = trim($raw);

        if (str_starts_with($raw, '\\')) {
            return ltrim($raw, '\\');
        }

        if ($raw === 'self' || $raw === 'static') {
            return $located->class;
        }

        $parts = explode('\\', $raw, 2);
        $first = strtolower($parts[0]);
        $rest = $parts[1] ?? null;

        if (isset($located->imports[$first])) {
            return $located->imports[$first] . ($rest !== null ? '\\' . $rest : '');
        }

        $namespace = $this->declarationNamespace($located);

        if ($namespace !== '') {
            $candidate = $namespace . '\\' . $raw;

            if (enum_exists($candidate) || class_exists($candidate)) {
                return $candidate;
            }

            return $candidate;
        }

        return $raw;
    }

    private function declarationNamespace(LocatedClass $located): string
    {
        $namespacedName = $located->classNode->namespacedName?->toString() ?? '';

        if ($namespacedName === '') {
            $namespacedName = $located->class;
        }

        $position = strrpos($namespacedName, '\\');

        return $position === false ? '' : substr($namespacedName, 0, $position);
    }

    private function expressionSpan(Node $node, LocatedClass $located, int $baseOffset, int $prefixLength): SourceSpan
    {
        $start = $baseOffset + max(0, $node->getStartFilePos() - $prefixLength);
        $end = $baseOffset + max(0, $node->getEndFilePos() - $prefixLength);

        return SourceSpan::fromOffsets($located->file, $located->source, $start, max($start, $end));
    }
}
