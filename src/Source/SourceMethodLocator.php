<?php

declare(strict_types=1);

namespace Pest\Formal\Source;

use Pest\Formal\Expression\SourceSpan;
use PhpParser\Error as PhpParserError;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;

/**
 * Resolves the exact AST node and source text of a named PHP method without
 * executing it. The class must be loadable so its declaring file is known,
 * but all source facts are read from the file through nikic/php-parser.
 */
final class SourceMethodLocator
{
    public function locate(string $class, string $method): LocatedMethod
    {
        $requestedClass = ltrim($class, '\\');

        if ($requestedClass === '' || ! class_exists($requestedClass)) {
            throw new SourceResolutionException("Class not found: {$class}");
        }

        $reflectionClass = new ReflectionClass($requestedClass);

        if (! $reflectionClass->hasMethod($method)) {
            throw new SourceResolutionException("Method not found: {$requestedClass}::{$method}");
        }

        $reflectionMethod = $reflectionClass->getMethod($method);
        $file = $reflectionMethod->getFileName();

        if ($file === false || ! is_file($file)) {
            throw new SourceResolutionException("Method source file is not readable: {$requestedClass}::{$method}");
        }

        $realFile = realpath($file);
        $file = $realFile === false ? $file : $realFile;
        $sourceCode = file_get_contents($file);

        if ($sourceCode === false) {
            throw new SourceResolutionException("Unable to read method source file: {$file}");
        }

        $declaringClass = $reflectionMethod->getDeclaringClass()->getName();
        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        try {
            $statements = $parser->parse($sourceCode);
        } catch (PhpParserError $error) {
            throw new SourceResolutionException(sprintf(
                'Unable to parse %s: %s at line %d',
                $file,
                $error->getRawMessage(),
                $error->getStartLine(),
            ));
        }

        if ($statements === null) {
            throw new SourceResolutionException("Unable to parse method source file: {$file}");
        }

        $tokens = array_values($parser->getTokens());
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());
        $traversedStatements = $traverser->traverse($statements);
        $statements = [];

        foreach ($traversedStatements as $traversedStatement) {
            if ($traversedStatement instanceof Stmt) {
                $statements[] = $traversedStatement;
            }
        }

        $classNode = null;
        $methodNode = null;

        foreach ((new NodeFinder())->findInstanceOf($statements, ClassLike::class) as $candidate) {
            if ($candidate->namespacedName === null || strcasecmp($candidate->namespacedName->toString(), $declaringClass) !== 0) {
                continue;
            }

            $classNode = $candidate;
            $methodNode = $candidate->getMethod($reflectionMethod->getName());

            break;
        }

        if (! $classNode instanceof ClassLike || ! $methodNode instanceof ClassMethod) {
            foreach ((new NodeFinder())->findInstanceOf($statements, ClassLike::class) as $candidate) {
                foreach ($candidate->getMethods() as $methodCandidate) {
                    if (strcasecmp($methodCandidate->name->toString(), $reflectionMethod->getName()) !== 0) {
                        continue;
                    }

                    $reflectionStart = $reflectionMethod->getStartLine();

                    if ($reflectionStart < $methodCandidate->getStartLine()
                        || $reflectionStart > $methodCandidate->getEndLine()) {
                        continue;
                    }

                    $classNode = $candidate;
                    $methodNode = $methodCandidate;

                    break 2;
                }
            }
        }

        if (! $classNode instanceof ClassLike) {
            throw new SourceResolutionException("Unable to locate class {$declaringClass} in {$file}.");
        }

        if (! $methodNode instanceof ClassMethod) {
            throw new SourceResolutionException("Unable to locate method {$declaringClass}::{$method} in {$file}.");
        }

        $source = $this->buildSource($declaringClass, $classNode, $methodNode, $file, $sourceCode, $tokens);

        return new LocatedMethod(
            source: $source,
            classNode: $classNode,
            methodNode: $methodNode,
            file: $file,
            sourceCode: $sourceCode,
            tokens: $tokens,
            statements: $statements,
        );
    }

    /**
     * @param  list<\PhpParser\Token>  $tokens
     */
    private function buildSource(
        string $className,
        ClassLike $classNode,
        ClassMethod $methodNode,
        string $file,
        string $sourceCode,
        array $tokens,
    ): MethodSource {
        $fileHash = hash('sha256', $sourceCode);
        $signatureNode = new ClassMethod($methodNode->name, [
            'flags' => $methodNode->flags,
            'byRef' => $methodNode->byRef,
            'params' => $methodNode->params,
            'returnType' => $methodNode->returnType,
            'stmts' => [],
            'attrGroups' => [],
        ]);
        $signature = trim((new Standard())->prettyPrint([$signatureNode]));
        $signatureHash = hash('sha256', $signature);
        $body = $this->bodyText($methodNode, $sourceCode, $tokens);
        $bodyHash = hash('sha256', $body);
        $classModifiers = $this->classModifiers($classNode);
        $classAttributesHash = hash('sha256', $this->attributeText($classNode->attrGroups, $sourceCode));
        $methodAttributesHash = hash('sha256', $this->attributeText($methodNode->attrGroups, $sourceCode));
        $declaration = $this->nodeText($methodNode, $sourceCode);
        $declarationHash = hash('sha256', $declaration);
        $fingerprint = hash('sha256', implode("\n", [
            'pest-formal-method/v2',
            'class=' . $className,
            'method=' . $methodNode->name->toString(),
            'file=' . $file,
            'fileHash=' . $fileHash,
            'classModifiers=' . $classModifiers,
            'classAttributes=' . $classAttributesHash,
            'methodAttributes=' . $methodAttributesHash,
            'declaration=' . $declarationHash,
            'signature=' . $signatureHash,
            'body=' . $bodyHash,
        ]));
        $span = SourceSpan::fromOffsets(
            $file,
            $sourceCode,
            $methodNode->getStartFilePos(),
            $methodNode->getEndFilePos(),
        );

        return new MethodSource(
            className: $className,
            methodName: $methodNode->name->toString(),
            file: $file,
            fileHash: $fileHash,
            signature: $signature,
            signatureHash: $signatureHash,
            bodyHash: $bodyHash,
            fingerprint: $fingerprint,
            span: $span,
            classModifiers: $classModifiers,
            classAttributesHash: $classAttributesHash,
            methodAttributesHash: $methodAttributesHash,
            declarationHash: $declarationHash,
        );
    }

    private function classModifiers(ClassLike $classNode): string
    {
        if (! $classNode instanceof \PhpParser\Node\Stmt\Class_) {
            return $classNode->name?->toString() ?? '';
        }

        $parts = [];

        if ($classNode->isAbstract()) {
            $parts[] = 'abstract';
        }

        if ($classNode->isFinal()) {
            $parts[] = 'final';
        }

        if ($classNode->isReadonly()) {
            $parts[] = 'readonly';
        }

        if ($classNode->extends !== null) {
            $parts[] = 'extends ' . $classNode->extends->toString();
        }

        foreach ($classNode->implements as $interface) {
            $parts[] = 'implements ' . $interface->toString();
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array<\PhpParser\Node\AttributeGroup>  $groups
     */
    private function attributeText(array $groups, string $sourceCode): string
    {
        return implode("\n", array_map(
            fn(\PhpParser\Node\AttributeGroup $group): string => $this->nodeText($group, $sourceCode),
            $groups,
        ));
    }

    private function nodeText(Node $node, string $sourceCode): string
    {
        $start = $node->getStartFilePos();
        $end = $node->getEndFilePos();

        if ($start < 0 || $end < $start) {
            return '';
        }

        return substr($sourceCode, $start, $end - $start + 1);
    }

    /**
     * @param  list<\PhpParser\Token>  $tokens
     */
    private function bodyText(ClassMethod $methodNode, string $sourceCode, array $tokens): string
    {
        $startToken = $methodNode->getStartTokenPos();
        $endToken = $methodNode->getEndTokenPos();
        $openPos = null;
        $closePos = null;

        for ($index = $startToken; $index <= $endToken && $index < count($tokens); $index++) {
            $token = $tokens[$index];

            if ($token->text === '{') {
                if ($openPos === null) {
                    $openPos = $token->pos;
                }
            }

            if ($token->text === '}') {
                $closePos = $token->pos;
            }
        }

        if ($openPos === null || $closePos === null || $closePos < $openPos) {
            return '';
        }

        $start = $openPos + 1;

        return substr($sourceCode, $start, $closePos - $start);
    }
}
