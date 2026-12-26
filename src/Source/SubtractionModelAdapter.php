<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

use Pest\Formal\Contract\ContractClause;
use Pest\Formal\Contract\ContractClauseKind;
use Pest\Formal\Contract\ContractExpressionContext;
use Pest\Formal\Contract\ContractParameter;
use Pest\Formal\Contract\ContractResult;
use Pest\Formal\Contract\ContractSource;
use Pest\Formal\Contract\MethodContract;
use Pest\Formal\Dsl\SymbolicExpressionParser;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\SourceSpan;
use Pest\Formal\Expression\VariableBinding;
use Pest\Formal\Expression\VariableEnvironment;
use PhpParser\Node\Identifier;

/**
 * Explicit adapter for the reviewed typed subtraction model:
 * requires `0 <= b`, ensures `$this->sub($a, $b) === $a - $b`. It deliberately reads
 * the method signature and recorded source identity, never the method body.
 */
final class SubtractionModelAdapter implements MethodModelAdapter
{
    public function __construct(
        private readonly SourceMethodLocator $locator = new SourceMethodLocator(),
        private readonly SymbolicExpressionParser $expressions = new SymbolicExpressionParser(),
    ) {}

    public function adapt(MethodSource $source): MethodContract
    {
        if ($source->methodName !== 'sub') {
            throw new ModelAdapterException(sprintf(
                'SubtractionModelAdapter only adapts a method named sub; got %s at %s.',
                $source->target(),
                $source->span->format(),
            ));
        }

        $located = $this->locator->locate($source->className, $source->methodName);

        if ($located->source->signatureHash !== $source->signatureHash) {
            throw new ModelAdapterException(sprintf(
                'Method signature changed since the source record for %s; re-discover before adapting. Recorded signature %s, current %s.',
                $source->target(),
                $source->signatureHash,
                $located->source->signatureHash,
            ));
        }

        $params = $located->methodNode->getParams();

        if (count($params) !== 2) {
            throw new ModelAdapterException("SubtractionModelAdapter requires exactly two int parameters (a, b) for {$source->target()}.");
        }

        $expected = ['a', 'b'];
        $parameters = [];
        $parameterBindings = [];

        foreach ($params as $index => $param) {
            if (! $param->var instanceof \PhpParser\Node\Expr\Variable || $param->var->name !== $expected[$index]) {
                throw new ModelAdapterException("SubtractionModelAdapter requires parameters \$a and \$b for {$source->target()}.");
            }

            if (! $param->type instanceof Identifier || $param->type->toString() !== 'int') {
                throw new ModelAdapterException("SubtractionModelAdapter requires int parameter \${$expected[$index]} for {$source->target()}.");
            }

            $span = SourceSpan::fromOffsets(
                $located->file,
                $located->sourceCode,
                $param->getStartFilePos(),
                $param->getEndFilePos(),
            );
            $parameters[] = new ContractParameter($expected[$index], ExpressionType::Integer, $span);
            $parameterBindings[] = new VariableBinding($expected[$index], ExpressionType::Integer, $span);
        }

        $returnType = $located->methodNode->returnType;

        if (! $returnType instanceof Identifier || $returnType->toString() !== 'int') {
            throw new ModelAdapterException("SubtractionModelAdapter requires an int return type for {$source->target()}.");
        }

        $resultSpan = SourceSpan::fromOffsets(
            $located->file,
            $located->sourceCode,
            $returnType->getStartFilePos(),
            $returnType->getEndFilePos(),
        );
        $result = new ContractResult(ExpressionType::Integer, $resultSpan);
        $requiresEnvironment = new VariableEnvironment($parameterBindings);
        $ensuresEnvironment = new VariableEnvironment($parameterBindings);
        $requiresContext = new ContractExpressionContext(
            ContractClauseKind::Requires,
            'sub',
            $parameterBindings,
            ExpressionType::Integer,
            isStatic: $located->methodNode->isStatic(),
        );
        $ensuresContext = new ContractExpressionContext(
            ContractClauseKind::Ensures,
            'sub',
            $parameterBindings,
            ExpressionType::Integer,
            isStatic: $located->methodNode->isStatic(),
        );

        $requiresClosure = fn($a, $b) => 0 <= $b;
        $ensuresClosure = fn($r, $a, $b) => $r === $a - $b;
        $requires = $this->clause($requiresClosure, $requiresEnvironment, $requiresContext);
        $ensures = $this->clause($ensuresClosure, $ensuresEnvironment, $ensuresContext);

        return new MethodContract(
            source: $source,
            parameters: $parameters,
            result: $result,
            requires: [$requires],
            ensures: [$ensures],
            sources: [ContractSource::ModelAdapter],
            methodIsStatic: $located->methodNode->isStatic(),
        );
    }

    private function clause(
        \Closure $closure,
        VariableEnvironment $environment,
        ContractExpressionContext $context,
    ): ContractClause {
        $parsed = $this->expressions->parseContractClosure($closure, $environment, $context, 'the subtraction model adapter');
        $span = $parsed->expression->span()
            ?? throw new ModelAdapterException('Model adapter clause did not resolve to a source span.');

        return new ContractClause($context->kind, $parsed->expression, $span, ContractSource::ModelAdapter);
    }
}
