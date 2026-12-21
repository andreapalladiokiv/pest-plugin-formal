<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Dsl\SymbolicExpressionParser;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\SourceSpan;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableEnvironment;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;

/**
 * Prototype extractor for the restricted straight-line candidate subset from
 * ADR 0001. Unsupported syntax fails closed with an exact source location.
 *
 * Because automatic PHP source translation is NO-GO, a successful prototype
 * extraction is marked experimental and never proof-eligible.
 */
final class StraightLineMethodExtractor
{
    private readonly SourceTranslationAssessment $assessment;

    public function __construct(
        private readonly SourceMethodLocator $locator = new SourceMethodLocator,
        private readonly SymbolicExpressionParser $expressions = new SymbolicExpressionParser,
        ?SourceTranslationAssessment $assessment = null,
    ) {
        $this->assessment = $assessment ?? SourceTranslationAssessment::current();
        $this->assessment->platform->assertRuntimeMatches();
    }

    public function extract(string $class, string $method, ?MethodSource $previous = null): MethodExtraction
    {
        return $this->extractLocated($this->locator->locate($class, $method), $previous);
    }

    public function extractOrThrow(string $class, string $method, ?MethodSource $previous = null): MethodExtraction
    {
        $extraction = $this->extract($class, $method, $previous);

        if ($extraction->rejection !== null) {
            throw new UnsupportedSourceException($extraction->rejection);
        }

        return $extraction;
    }

    public function extractLocated(LocatedMethod $located, ?MethodSource $previous = null): MethodExtraction
    {
        $this->assessment->platform->assertRuntimeMatches();
        $source = $located->source;
        $change = $previous === null ? null : $source->changesFrom($previous);

        if (! $this->hasStrictTypes($located->statements)) {
            return $this->reject(
                $located,
                new SourceRejection(
                    'missing_strict_types',
                    new SourceSpan($located->file, 1, 1, 1, 1),
                    'Source must declare(strict_types=1) to enter the restricted extraction boundary.',
                ),
                $change,
            );
        }

        $classNode = $located->classNode;

        if (! $classNode instanceof Class_ || ! $classNode->isFinal()) {
            return $this->reject(
                $located,
                new SourceRejection(
                    'non_final_class',
                    $this->nodeSpan($located, $classNode),
                    'Only final classes are accepted by the restricted source boundary.',
                ),
                $change,
            );
        }

        $methodNode = $located->methodNode;
        $methodSpan = $this->nodeSpan($located, $methodNode);
        $bindings = [];

        if ($methodNode->stmts === null) {
            return $this->reject(
                $located,
                new SourceRejection('unsupported_signature', $methodSpan, 'Abstract or interface methods have no body to extract.'),
                $change,
            );
        }

        foreach ($methodNode->getParams() as $param) {
            $paramSpan = $this->nodeSpan($located, $param);

            if (! $param->var instanceof Expr\Variable || ! is_string($param->var->name)) {
                return $this->reject($located, new SourceRejection('unsupported_signature', $paramSpan, 'Only simple named parameters are supported.'), $change);
            }

            if ($param->byRef || $param->variadic || $param->default !== null) {
                return $this->reject(
                    $located,
                    new SourceRejection(
                        'unsupported_signature',
                        $paramSpan,
                        "Parameter \${$param->var->name} must not be a reference, variadic or have a default value.",
                    ),
                    $change,
                );
            }

            $type = $this->resolveType($located, $param->type, $paramSpan, "parameter \${$param->var->name}");

            if ($type instanceof SourceRejection) {
                return $this->reject($located, $type, $change);
            }

            $bindings[] = new VariableBinding($param->var->name, $type, $paramSpan);
        }

        $returnType = $this->resolveType($located, $methodNode->returnType, $methodSpan, 'return value');

        if ($returnType instanceof SourceRejection) {
            return $this->reject($located, $returnType, $change);
        }

        $statements = $methodNode->stmts;

        if (count($statements) !== 1 || ! $statements[0] instanceof Stmt\Return_ || $statements[0]->expr === null) {
            $rejection = $this->inspectStatements($statements, $located) ?? new SourceRejection(
                'unsupported_control_flow',
                $methodSpan,
                'Method must contain a single straight-line return expression.',
            );

            return $this->reject($located, $rejection, $change);
        }

        $returnExpression = $statements[0]->expr;
        $forbidden = $this->inspectForbiddenNode($returnExpression, $located);

        if ($forbidden !== null) {
            return $this->reject($located, $forbidden, $change);
        }

        $environment = new VariableEnvironment($bindings);

        try {
            $expression = $this->expressions->parseNode(
                $returnExpression,
                $environment,
                fn (Node $node): SourceSpan => $this->nodeSpan($located, $node),
            );
        } catch (ParseException $exception) {
            return $this->reject(
                $located,
                new SourceRejection(
                    'unsupported_expression',
                    $exception->span ?? $methodSpan,
                    $exception->reason,
                ),
                $change,
            );
        }

        if ($expression->type() !== $returnType) {
            return $this->reject(
                $located,
                new SourceRejection(
                    'unsupported_return_type',
                    $this->nodeSpan($located, $returnExpression),
                    "Extracted return expression has type {$expression->type()->value} but the method declares return type {$returnType->value}.",
                ),
                $change,
            );
        }

        return new MethodExtraction(
            source: $source,
            status: ExtractionStatus::Extracted,
            translationApproved: $this->assessment->isApproved(),
            bindings: $bindings,
            expression: $expression,
            change: $change,
        );
    }

    /**
     * @param  array<Stmt>  $statements
     */
    private function hasStrictTypes(array $statements): bool
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Declare_) {
                foreach ($statement->declares as $declare) {
                    if ($declare->key->toString() === 'strict_types'
                        && $declare->value instanceof Scalar\Int_
                        && $declare->value->value === 1) {
                        return true;
                    }
                }
            }

            if ($statement instanceof Stmt\Namespace_ && $this->hasStrictTypes($statement->stmts)) {
                return true;
            }
        }

        return false;
    }

    private function resolveType(LocatedMethod $located, mixed $typeNode, SourceSpan $fallbackSpan, string $subject): ExpressionType|SourceRejection
    {
        if (! $typeNode instanceof Identifier) {
            return new SourceRejection(
                'unsupported_signature',
                $fallbackSpan,
                "Extracted {$subject} must have a declared int or bool type; union, nullable, missing and other types are not supported.",
            );
        }

        return match ($typeNode->toString()) {
            'int' => ExpressionType::Integer,
            'bool' => ExpressionType::Boolean,
            default => new SourceRejection(
                'unsupported_signature',
                $this->nodeSpan($located, $typeNode),
                "Unsupported extracted {$subject} type {$typeNode->toString()}; only int and bool are supported.",
            ),
        };
    }

    /**
     * @param  array<Stmt>  $statements
     */
    private function inspectStatements(array $statements, LocatedMethod $located): ?SourceRejection
    {
        if ($statements === []) {
            return null;
        }

        foreach ($statements as $index => $statement) {
            $span = $this->nodeSpan($located, $statement);

            if ($index === 0 && $statement instanceof Stmt\Return_ && $statement->expr !== null) {
                if (count($statements) > 1) {
                    $next = $statements[1];

                    return new SourceRejection(
                        'unsupported_control_flow',
                        $this->nodeSpan($located, $next),
                        'Only a single return statement is supported; additional straight-line statements are not allowed.',
                    );
                }

                continue;
            }

            if ($statement instanceof Stmt\Return_) {
                return new SourceRejection('unsupported_control_flow', $span, 'Only a single return statement with an expression is supported.');
            }

            if ($statement instanceof Stmt\If_
                || $statement instanceof Stmt\Switch_
                || $statement instanceof Stmt\For_
                || $statement instanceof Stmt\Foreach_
                || $statement instanceof Stmt\While_
                || $statement instanceof Stmt\Do_
                || $statement instanceof Stmt\TryCatch
                || $statement instanceof Stmt\Goto_
                || $statement instanceof Stmt\Label
                || $statement instanceof Stmt\Break_
                || $statement instanceof Stmt\Continue_) {
                $kind = match (true) {
                    $statement instanceof Stmt\If_ => 'if',
                    $statement instanceof Stmt\Switch_ => 'switch',
                    $statement instanceof Stmt\For_ => 'for',
                    $statement instanceof Stmt\Foreach_ => 'foreach',
                    $statement instanceof Stmt\While_ => 'while',
                    $statement instanceof Stmt\Do_ => 'do/while',
                    $statement instanceof Stmt\TryCatch => 'try/catch',
                    $statement instanceof Stmt\Goto_ => 'goto',
                    $statement instanceof Stmt\Label => 'goto label',
                    default => 'loop control',
                };

                return new SourceRejection(
                    'unsupported_control_flow',
                    $span,
                    "Control flow ({$kind}) is not supported in straight-line methods.",
                );
            }

            if ($statement instanceof Stmt\Expression) {
                $forbidden = $this->inspectForbiddenNode($statement->expr, $located);

                if ($forbidden !== null) {
                    return $forbidden;
                }

                return new SourceRejection(
                    'side_effect',
                    $span,
                    'Expression statements may have side effects and are not supported.',
                );
            }

            if ($statement instanceof Stmt\Echo_
                || $statement instanceof Stmt\Unset_
                || $statement instanceof Stmt\Global_
                || $statement instanceof Stmt\Static_) {
                return new SourceRejection(
                    'side_effect',
                    $span,
                    'Statement '.$statement->getType().' may have side effects and is not supported.',
                );
            }

            return new SourceRejection(
                'unsupported_syntax',
                $span,
                'Unsupported statement '.$statement->getType().' in straight-line method.',
            );
        }

        return null;
    }

    private function inspectForbiddenNode(Node $node, LocatedMethod $located): ?SourceRejection
    {
        if ($node instanceof Expr) {
            $span = $this->nodeSpan($located, $node);

            if ($node instanceof Expr\Assign
                || $node instanceof Expr\AssignOp
                || $node instanceof Expr\AssignRef
                || $node instanceof Expr\PostInc
                || $node instanceof Expr\PreInc
                || $node instanceof Expr\PostDec
                || $node instanceof Expr\PreDec
                || $node instanceof Expr\Yield_
                || $node instanceof Expr\YieldFrom
                || $node instanceof Expr\Throw_) {
                return new SourceRejection('side_effect', $span, 'Side effects (assignments, mutations, yields or throws) are not supported.');
            }

            if ($node instanceof Expr\FuncCall) {
                if (! $node->name instanceof Node\Name) {
                    return new SourceRejection('dynamic_call', $span, 'Dynamic calls are not supported in straight-line methods.');
                }

                return new SourceRejection(
                    'unsupported_call',
                    $span,
                    'Function call '.$node->name->toString().'() may have side effects and is not supported.',
                );
            }

            if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
                if (! $node->name instanceof Identifier) {
                    return new SourceRejection('dynamic_call', $span, 'Dynamic method calls are not supported in straight-line methods.');
                }

                return new SourceRejection(
                    'unsupported_call',
                    $span,
                    'Method call ->'.$node->name->toString().'() may have side effects and is not supported.',
                );
            }

            if ($node instanceof Expr\StaticCall) {
                if (! $node->class instanceof Node\Name || ! $node->name instanceof Identifier) {
                    return new SourceRejection('dynamic_call', $span, 'Dynamic static calls are not supported in straight-line methods.');
                }

                return new SourceRejection(
                    'unsupported_call',
                    $span,
                    'Static call '.$node->class->toString().'::'.$node->name->toString().'() is not supported.',
                );
            }

            if ($node instanceof Expr\New_ || $node instanceof Expr\Clone_) {
                return new SourceRejection('unsupported_call', $span, 'Object construction or cloning is not supported in straight-line methods.');
            }

            if ($node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch) {
                return new SourceRejection('unsupported_expression', $span, 'Property access is not supported in straight-line methods.');
            }

            if ($node instanceof Expr\Variable && ! is_string($node->name)) {
                return new SourceRejection('dynamic_call', $span, 'Variable variables are not supported in straight-line methods.');
            }

            if ($node instanceof Expr\Match_) {
                return new SourceRejection('unsupported_control_flow', $span, 'Control flow (match) is not supported in straight-line methods.');
            }

            if ($node instanceof Expr\Include_ || $node instanceof Expr\Eval_ || $node instanceof Expr\ShellExec || $node instanceof Expr\Exit_) {
                return new SourceRejection('side_effect', $span, 'Include, eval, shell execution and exit are not supported in straight-line methods.');
            }

            if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
                return new SourceRejection('unsupported_expression', $span, 'Nested closures are not supported in straight-line methods.');
            }
        }

        $subNodes = get_object_vars($node);

        foreach ($node->getSubNodeNames() as $name) {
            $value = $subNodes[$name] ?? null;

            if ($value instanceof Node) {
                $rejection = $this->inspectForbiddenNode($value, $located);

                if ($rejection !== null) {
                    return $rejection;
                }
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    if ($item instanceof Node) {
                        $rejection = $this->inspectForbiddenNode($item, $located);

                        if ($rejection !== null) {
                            return $rejection;
                        }
                    }
                }
            }
        }

        return null;
    }

    private function reject(LocatedMethod $located, SourceRejection $rejection, ?MethodSourceChange $change): MethodExtraction
    {
        return new MethodExtraction(
            source: $located->source,
            status: ExtractionStatus::Rejected,
            translationApproved: $this->assessment->isApproved(),
            rejection: $rejection,
            change: $change,
        );
    }

    private function nodeSpan(LocatedMethod $located, Node $node): SourceSpan
    {
        return SourceSpan::fromOffsets(
            $located->file,
            $located->sourceCode,
            $node->getStartFilePos(),
            $node->getEndFilePos(),
        );
    }
}
