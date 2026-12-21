<?php

declare(strict_types=1);

namespace Pest\Formal\Dsl;

use Closure;
use Pest\Formal\Domain\FiniteEnum;
use Pest\Formal\Expression\BinaryExpression;
use Pest\Formal\Expression\BinaryOperator;
use Pest\Formal\Expression\BooleanLiteral;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\EnumCaseReference;
use Pest\Formal\Expression\ExpressionDescriptions;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\ExpressionTypeException;
use Pest\Formal\Expression\IntegerLiteral;
use Pest\Formal\Expression\MatchArm;
use Pest\Formal\Expression\MatchExpression;
use Pest\Formal\Expression\SourceSpan;
use Pest\Formal\Expression\UnknownVariableException;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableEnvironment;
use Pest\Formal\Expression\VariableReference;
use PhpParser\Error as PhpParserError;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Expr\Closure as ClosureNode;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Match_ as MatchExpressionNode;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\NodeConnectingVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use ReflectionFunction;
use RuntimeException;

/**
 * @api
 */
final class SymbolicExpressionParser
{
    /** @var array<string, list<Node\FunctionLike>> */
    private array $closureCache = [];

    /**
     * Parses a closure symbolically from its source file. The closure is never
     * invoked: only the AST nodes matching the closure's source span are read.
     */
    public function parse(Closure $closure, VariableEnvironment $declared): Expression
    {
        return $this->parseClosure($closure, $declared)->expression;
    }

    /**
     * Parses a closure symbolically and also returns the resolved closure
     * parameter bindings with their source spans.
     */
    public function parseClosure(
        Closure $closure,
        VariableEnvironment $declared,
        string $environmentLabel = 'forAll()',
    ): ParsedClosureExpression
    {
        [$node, $file, $source] = $this->locateClosure($closure);
        [$environment, $bindings] = $this->bindParameters($node, $declared, $file, $source, $environmentLabel);

        if ($node instanceof ArrowFunction) {
            $body = $node->expr;
        } else {
            if (count($node->stmts) !== 1 || ! $node->stmts[0] instanceof Node\Stmt\Return_ || $node->stmts[0]->expr === null) {
                $span = $this->span($file, $source, $node);
                throw new ParseException($span, 'Only arrow functions and closures with a single return expression are supported.');
            }

            $body = $node->stmts[0]->expr;
        }

        $expression = $this->parseNode(
            $body,
            $environment,
            fn (Node $node): SourceSpan => $this->span($file, $source, $node),
        );

        return new ParsedClosureExpression($expression, $bindings);
    }

    /**
     * Parses a PHP expression AST node into the typed model using a caller
     * supplied source span resolver. Used by contracts and source extraction.
     *
     * @param  callable(Node): SourceSpan  $spanResolver
     */
    public function parseNode(Expr $node, VariableEnvironment $environment, callable $spanResolver): Expression
    {
        return $this->parseExpressionNode($node, $environment, $spanResolver);
    }

    /**
     * @return array{ArrowFunction|ClosureNode, string, string}
     */
    private function locateClosure(Closure $closure): array
    {
        $reflection = new ReflectionFunction($closure);
        $file = $reflection->getFileName();
        $startLine = $reflection->getStartLine();
        $endLine = $reflection->getEndLine();

        if ($file === false || $startLine === false || $endLine === false || ! is_file($file)) {
            throw new ParseException(null, 'The closure does not have a readable source file location.');
        }

        $source = file_get_contents($file);

        if ($source === false) {
            throw new ParseException(
                new SourceSpan($file, max(1, (int) $startLine), 1, max(1, (int) $endLine), 1),
                'Unable to read the closure source file.',
            );
        }

        // Key parsed ASTs by source content rather than mtime/size so a fast
        // same-size rewrite can never reuse a stale AST within one file system
        // timestamp tick.
        $cacheKey = $file.'#'.hash('sha256', $source);

        if (! isset($this->closureCache[$cacheKey])) {
            $this->closureCache[$cacheKey] = $this->findClosures($file, $source);
        }

        $matches = [];

        foreach ($this->closureCache[$cacheKey] as $candidate) {
            if ($candidate->getStartLine() === $startLine) {
                $matches[] = $candidate;
            }
        }

        $span = new SourceSpan($file, max(1, (int) $startLine), 1, max(1, (int) $endLine), 1);

        if ($matches === []) {
            throw new ParseException(
                $span,
                "Unable to locate the closure in {$file} between lines {$startLine} and {$endLine}; the source file may be stale.",
            );
        }

        if (count($matches) > 1) {
            throw new ParseException(
                $span,
                "Ambiguous closure location: ".count($matches)." closures share {$file}:{$startLine}-{$endLine}. Place each property closure on its own line.",
            );
        }

        $node = $matches[0];

        if (! $node instanceof ArrowFunction && ! $node instanceof ClosureNode) {
            throw new ParseException($span, 'Only arrow functions and single-return closures are supported.');
        }

        return [$node, $file, $source];
    }

    /**
     * @return list<ArrowFunction|ClosureNode>
     */
    private function findClosures(string $file, string $source): array
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();

        try {
            $statements = $parser->parse($source);
        } catch (PhpParserError $error) {
            throw new ParseException(
                new SourceSpan($file, max(1, $error->getStartLine()), 1, max(1, $error->getStartLine() + $error->getEndLine() - $error->getStartLine()), 1),
                'Unable to parse PHP source: '.$error->getRawMessage(),
            );
        }

        if ($statements === null) {
            return [];
        }

        $closures = [];
        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        $traverser->addVisitor(new class($closures) extends NodeVisitorAbstract
        {
            /** @param list<ArrowFunction|ClosureNode> $closures */
            public function __construct(private array &$closures) {}

            public function enterNode(Node $node): null
            {
                if ($node instanceof ArrowFunction || $node instanceof ClosureNode) {
                    $this->closures[] = $node;
                }

                return null;
            }
        });
        $traverser->addVisitor(new NodeConnectingVisitor);
        $traverser->traverse($statements);

        return $closures;
    }

    /**
     * @return array{VariableEnvironment, list<VariableBinding>}
     */
    private function bindParameters(
        ArrowFunction|ClosureNode $node,
        VariableEnvironment $declared,
        string $file,
        string $source,
        string $environmentLabel = 'forAll()',
    ): array {
        if ($node instanceof ClosureNode && $node->uses !== []) {
            throw new ParseException($this->span($file, $source, $node), 'Closure `use` variables are not supported; pass variables as parameters.');
        }

        if ($node->static) {
            // Staticness does not change symbolic interpretation, so accept it.
        }

        if ($node->returnType !== null) {
            throw new ParseException($this->span($file, $source, $node->returnType), 'Closure return type declarations are not supported in symbolic properties.');
        }

        $bindings = [];
        $seen = [];

        foreach ($node->getParams() as $param) {
            $paramSpan = $this->span($file, $source, $param);

            if (! $param->var instanceof Variable || ! is_string($param->var->name)) {
                throw new ParseException($paramSpan, 'Only simple named closure parameters are supported.');
            }

            if ($param->byRef || $param->variadic || $param->default !== null || $param->type !== null) {
                throw new ParseException($paramSpan, 'Closure parameters must be plain named parameters without types, defaults, references or variadics.');
            }

            $name = $param->var->name;

            if (! $declared->has($name)) {
                throw new ParseException($paramSpan, "Unknown parameter \${$name}: it is not declared in {$environmentLabel}.");
            }

            if (isset($seen[$name])) {
                throw new ParseException($paramSpan, "Duplicate closure parameter \${$name}.");
            }

            $seen[$name] = true;
            $binding = $declared->binding($name);
            $bindings[] = new VariableBinding($name, $binding->type, $paramSpan, $binding->enumClass);
        }

        return [new VariableEnvironment($bindings), $bindings];
    }

    /**
     * @param  callable(Node): SourceSpan  $spanResolver
     */
    private function parseExpressionNode(Expr $node, VariableEnvironment $environment, callable $spanResolver): Expression
    {
        $span = $spanResolver($node);

        if ($node instanceof Scalar\Int_) {
            if (! is_int($node->value)) {
                throw new ParseException($span, 'Integer literal is outside the supported PHP integer range.');
            }

            return new IntegerLiteral($node->value, $span);
        }

        if ($node instanceof Scalar\Float_) {
            throw new ParseException($span, 'Floating-point literals are not supported; the DSL uses unbounded mathematical integers.');
        }

        if ($node instanceof Scalar\String_) {
            throw new ParseException($span, 'String literals are not supported in symbolic properties.');
        }

        if ($node instanceof Cast) {
            throw new ParseException($span, 'Casts perform implicit or explicit coercion and are not supported in symbolic properties.');
        }

        if ($node instanceof ConstFetch) {
            $name = $node->name->toString();

            if ($name === 'true' || $name === 'false') {
                return new BooleanLiteral($name === 'true', $span);
            }

            throw new ParseException($span, "Unsupported constant {$name}; only true and false booleans are supported.");
        }

        if ($node instanceof Variable) {
            if (! is_string($node->name)) {
                throw new ParseException($span, 'Variable variables are not supported in symbolic properties.');
            }

            try {
                return $environment->reference($node->name, $span);
            } catch (UnknownVariableException) {
                throw new ParseException($span, "Unknown variable \${$node->name}: reference only parameters declared on the closure and in forAll().");
            }
        }

        if ($node instanceof ClassConstFetch) {
            return $this->parseEnumCase($node, $span);
        }

        if ($node instanceof MatchExpressionNode) {
            return $this->parseMatch($node, $environment, $spanResolver, $span);
        }

        if ($node instanceof Expr\UnaryMinus) {
            $inner = $this->parseExpressionNode($node->expr, $environment, $spanResolver);

            if ($inner->type() !== ExpressionType::Integer) {
                throw new ParseException($span, 'Unary minus requires an integer operand.');
            }

            if ($inner instanceof IntegerLiteral) {
                return new IntegerLiteral(-$inner->value, $span);
            }

            return new BinaryExpression(BinaryOperator::Subtract, new IntegerLiteral(0, $span), $inner, $span);
        }

        if ($node instanceof Expr\UnaryPlus) {
            $inner = $this->parseExpressionNode($node->expr, $environment, $spanResolver);

            if ($inner->type() !== ExpressionType::Integer) {
                throw new ParseException($span, 'Unary plus requires an integer operand.');
            }

            return $inner;
        }

        if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp || $node instanceof Expr\AssignRef
            || $node instanceof Expr\PostInc || $node instanceof Expr\PreInc
            || $node instanceof Expr\PostDec || $node instanceof Expr\PreDec) {
            throw new ParseException($span, 'Mutations and assignments are not supported in symbolic properties.');
        }

        if ($node instanceof Expr\CallLike || $node instanceof Expr\New_ || $node instanceof Expr\Clone_
            || $node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall || $node instanceof Expr\NullsafeMethodCall
            || $node instanceof Expr\FuncCall) {
            throw new ParseException($span, 'Function, method and constructor calls are not supported in symbolic properties.');
        }

        if ($node instanceof BinaryOp) {
            return $this->parseBinary($node, $environment, $spanResolver, $span);
        }

        throw new ParseException($span, 'Unsupported PHP expression '.get_class($node).' in symbolic property.');
    }

    private function parseEnumCase(ClassConstFetch $node, SourceSpan $span): Expression
    {
        if (! $node->class instanceof Node\Name) {
            throw new ParseException($span, 'Enum case references require a named finite enum class.');
        }

        if (! $node->name instanceof Node\Identifier) {
            throw new ParseException($span, 'Dynamic enum case references are not supported.');
        }

        $class = ltrim($node->class->toString(), '\\');
        $case = $node->name->toString();

        if ($case === 'class') {
            throw new ParseException($span, "ClassName::class is not a finite enum case expression ({$class}::class).");
        }

        if (! enum_exists($class)) {
            throw new ParseException($span, "Unsupported enum case {$class}::{$case}: {$class} is not a declared finite PHP enum.");
        }

        $enum = FiniteEnum::fromClass($class);

        if (! $enum->hasCase($case)) {
            throw new ParseException(
                $span,
                "Unknown enum case {$enum->class}::{$case}; declared cases: ".implode(', ', $enum->caseNames()).'.',
            );
        }

        return new EnumCaseReference($enum->class, $case, $span);
    }

    /**
     * @param  callable(Node): SourceSpan  $spanResolver
     */
    private function parseMatch(
        MatchExpressionNode $node,
        VariableEnvironment $environment,
        callable $spanResolver,
        SourceSpan $span,
    ): Expression {
        $subject = $this->parseExpressionNode($node->cond, $environment, $spanResolver);

        if ($subject->type() !== ExpressionType::Enum) {
            throw new ParseException(
                $spanResolver($node->cond),
                'Match expressions are supported only over finite enum subjects; got '.ExpressionDescriptions::describe($subject).'.',
            );
        }

        $enumClass = ExpressionDescriptions::enumClass($subject);

        if ($enumClass === null) {
            throw new ParseException($span, 'Match subject does not resolve to a finite enum class.');
        }

        $enum = FiniteEnum::fromClass($enumClass);
        $seen = [];
        $arms = [];

        foreach ($node->arms as $armNode) {
            $armSpan = $spanResolver($armNode);

            if ($armNode->conds === null) {
                throw new ParseException(
                    $armSpan,
                    "Default match branch is unsupported for finite enum {$enum->class}; enumerate every case explicitly.",
                );
            }

            $cases = [];

            foreach ($armNode->conds as $condition) {
                $conditionSpan = $spanResolver($condition);
                $caseExpression = $this->parseExpressionNode($condition, $environment, $spanResolver);

                if (! $caseExpression instanceof EnumCaseReference) {
                    throw new ParseException(
                        $conditionSpan,
                        "Unsupported match branch for finite enum {$enum->class}: expected a case reference of {$enum->class}, got "
                        .ExpressionDescriptions::describe($caseExpression).'.',
                    );
                }

                if ($caseExpression->enumClass !== $enum->class) {
                    throw new ParseException(
                        $conditionSpan,
                        "Unsupported match branch {$caseExpression->label()} for finite enum {$enum->class}; cases must belong to {$enum->class}.",
                    );
                }

                if (isset($seen[$caseExpression->caseName])) {
                    throw new ParseException(
                        $conditionSpan,
                        "Duplicate match branch for {$caseExpression->label()}; first branch at {$seen[$caseExpression->caseName]}.",
                    );
                }

                $seen[$caseExpression->caseName] = $conditionSpan->format();
                $cases[] = $caseExpression;
            }

            $result = $this->parseExpressionNode($armNode->body, $environment, $spanResolver);
            $arms[] = new MatchArm($cases, $result, $armSpan);
        }

        $missing = array_values(array_filter(
            $enum->cases,
            static fn ($case): bool => ! isset($seen[$case->name]),
        ));

        if ($missing !== []) {
            $detail = implode(', ', array_map(
                static fn ($case): string => $case->describe(),
                $missing,
            ));

            throw new ParseException(
                $span,
                "Match expression on {$enum->class} is not exhaustive; missing ".count($missing)." case(s): {$detail}.",
            );
        }

        try {
            return new MatchExpression($subject, $arms, $span);
        } catch (\InvalidArgumentException $exception) {
            throw new ParseException($span, $exception->getMessage());
        }
    }

    private function parseBinary(BinaryOp $node, VariableEnvironment $environment, callable $spanResolver, SourceSpan $span): Expression
    {
        $operator = match (true) {
            $node instanceof BinaryOp\Plus => BinaryOperator::Add,
            $node instanceof BinaryOp\Minus => BinaryOperator::Subtract,
            $node instanceof BinaryOp\Smaller => BinaryOperator::LessThan,
            $node instanceof BinaryOp\SmallerOrEqual => BinaryOperator::LessOrEqual,
            $node instanceof BinaryOp\Greater => BinaryOperator::GreaterThan,
            $node instanceof BinaryOp\GreaterOrEqual => BinaryOperator::GreaterOrEqual,
            $node instanceof BinaryOp\Identical => BinaryOperator::Equal,
            $node instanceof BinaryOp\NotIdentical => BinaryOperator::NotEqual,
            $node instanceof BinaryOp\BooleanAnd => BinaryOperator::And,
            $node instanceof BinaryOp\Equal, $node instanceof BinaryOp\NotEqual => throw new ParseException(
                $span,
                'Loose comparison '.($node instanceof BinaryOp\Equal ? '==' : '!=').' performs implicit coercion; use '.(($node instanceof BinaryOp\Equal) ? '===' : '!==').' instead.',
            ),
            $node instanceof BinaryOp\LogicalAnd, $node instanceof BinaryOp\LogicalOr, $node instanceof BinaryOp\BooleanOr => throw new ParseException(
                $span,
                'The operator '.$node->getOperatorSigil().' is not supported; use && for conjunction.',
            ),
            $node instanceof BinaryOp\Concat => throw new ParseException(
                $span,
                'String concatenation performs implicit coercion and is not supported in symbolic properties.',
            ),
            default => throw new ParseException(
                $span,
                'Operator '.$node->getOperatorSigil().' is not supported in symbolic properties.',
            ),
        };

        $left = $this->parseExpressionNode($node->left, $environment, $spanResolver);
        $right = $this->parseExpressionNode($node->right, $environment, $spanResolver);

        try {
            return new BinaryExpression($operator, $left, $right, $span);
        } catch (ExpressionTypeException $exception) {
            throw new ParseException($span, $exception->getMessage());
        }
    }

    private function span(string $file, string $source, Node $node): SourceSpan
    {
        $start = $node->getStartFilePos();
        $end = $node->getEndFilePos();
        [$startLine, $startColumn] = $this->lineColumn($source, $start);
        [$endLine, $endColumn] = $this->lineColumn($source, max($start, $end));

        return new SourceSpan($file, $startLine, $startColumn, $endLine, $endColumn);
    }

    /**
     * @return array{int, int}
     */
    private function lineColumn(string $source, int $offset): array
    {
        $offset = max(0, min($offset, strlen($source)));
        $prefix = substr($source, 0, $offset);
        $line = substr_count($prefix, "\n") + 1;
        $lastNewline = strrpos($prefix, "\n");
        $column = $lastNewline === false ? $offset + 1 : $offset - $lastNewline;

        return [$line, max(1, $column)];
    }
}
