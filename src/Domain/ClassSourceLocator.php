<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use InvalidArgumentException;
use Pest\Formal\Expression\SourceSpan;
use PhpParser\Error as PhpParserError;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use ReflectionClass;

/**
 * Locates the exact PHP class AST and source text without executing the class.
 * Shared by value-object mapping validation and domain contract resolution.
  * @api
  */
final class ClassSourceLocator
{
    /** @var array<string, LocatedClass> */
    private array $cache = [];

    public function locate(string $class): LocatedClass
    {
        $normalized = ltrim(trim($class), '\\');

        if ($normalized === '') {
            throw new InvalidArgumentException('Class name must not be empty.');
        }

        if (isset($this->cache[$normalized])) {
            return $this->cache[$normalized];
        }

        if (! class_exists($normalized) && ! enum_exists($normalized)) {
            throw new InvalidArgumentException("Class not found: {$normalized}");
        }

        $reflection = new ReflectionClass($normalized);
        $file = $reflection->getFileName();

        if ($file === false || ! is_file($file)) {
            throw new InvalidArgumentException("Class source file is not readable: {$normalized}");
        }

        $source = file_get_contents($file);

        if ($source === false) {
            throw new InvalidArgumentException("Unable to read class source file: {$file}");
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        try {
            $statements = $parser->parse($source);
        } catch (PhpParserError $error) {
            throw new InvalidArgumentException("Unable to parse {$file}: {$error->getRawMessage()}");
        }

        if ($statements === null) {
            throw new InvalidArgumentException("Unable to parse {$file}.");
        }

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());
        $statements = $traverser->traverse($statements);
        $classNode = null;

        foreach ((new NodeFinder())->findInstanceOf($statements, ClassLike::class) as $candidate) {
            if (! $candidate instanceof Class_ && ! $candidate instanceof Enum_) {
                continue;
            }

            if ($candidate->namespacedName !== null
                && strcasecmp($candidate->namespacedName->toString(), $normalized) === 0) {
                $classNode = $candidate;

                break;
            }
        }

        if (! $classNode instanceof Class_ && ! $classNode instanceof Enum_) {
            throw new InvalidArgumentException("Unable to locate class declaration {$normalized} in {$file}.");
        }

        return $this->cache[$normalized] = new LocatedClass(
            class: $normalized,
            file: $file,
            source: $source,
            classNode: $classNode,
            span: SourceSpan::fromOffsets(
                $file,
                $source,
                $classNode->getStartFilePos(),
                $classNode->getEndFilePos(),
            ),
            imports: $this->collectImports($statements, $classNode),
        );
    }

    public function locateMethodDeclaration(string $class, string $method): ?LocatedClass
    {
        $normalized = ltrim(trim($class), '\\');

        if ($normalized === '' || ! class_exists($normalized)) {
            return null;
        }

        $reflection = new ReflectionClass($normalized);

        if (! $reflection->hasMethod($method)) {
            return null;
        }

        $reflectionMethod = $reflection->getMethod($method);
        $declaringClass = $reflectionMethod->getDeclaringClass()->getName();
        $file = $reflectionMethod->getFileName();

        if ($file === false || ! is_file($file)) {
            return null;
        }

        $realFile = realpath($file);
        $file = $realFile === false ? $file : $realFile;
        $source = file_get_contents($file);

        if ($source === false) {
            return null;
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        try {
            $statements = $parser->parse($source);
        } catch (PhpParserError $error) {
            throw new InvalidArgumentException("Unable to parse {$file}: {$error->getRawMessage()}");
        }

        if ($statements === null) {
            throw new InvalidArgumentException("Unable to parse {$file}.");
        }

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());
        $statements = $traverser->traverse($statements);
        $classNode = null;

        foreach ((new NodeFinder())->findInstanceOf($statements, ClassLike::class) as $candidate) {
            foreach ($candidate->getMethods() as $methodNode) {
                if (strcasecmp($methodNode->name->toString(), $reflectionMethod->getName()) !== 0) {
                    continue;
                }

                $reflectionStart = $reflectionMethod->getStartLine();

                if ($reflectionStart >= $methodNode->getStartLine() && $reflectionStart <= $methodNode->getEndLine()) {
                    $classNode = $candidate;

                    break 2;
                }
            }
        }

        if (! $classNode instanceof ClassLike) {
            return null;
        }

        return new LocatedClass(
            class: $declaringClass,
            file: $file,
            source: $source,
            classNode: $classNode,
            span: SourceSpan::fromOffsets(
                $file,
                $source,
                $classNode->getStartFilePos(),
                $classNode->getEndFilePos(),
            ),
            imports: $this->collectImports($statements, $classNode),
        );
    }

    /**
     * @param  array<\PhpParser\Node>  $statements  Name-resolved statements from the declaration file.
     * @return array<string, string>
     */
    public function importsFromStatements(array $statements, ClassLike $classNode): array
    {
        return $this->collectImports($statements, $classNode);
    }

    /**
     * @param  array<\PhpParser\Node>  $statements
     * @return array<string, string>
     */
    private function collectImports(array $statements, ClassLike $classNode): array
    {
        $namespacedName = $classNode->namespacedName?->toString() ?? '';
        $position = strrpos($namespacedName, '\\');
        $namespace = $position === false ? '' : substr($namespacedName, 0, $position);

        $relevant = [];

        foreach ($statements as $statement) {
            if ($statement instanceof Namespace_) {
                $name = $statement->name?->toString() ?? '';

                if (strcasecmp($name, $namespace) !== 0) {
                    continue;
                }

                foreach ($statement->stmts as $inner) {
                    if ($inner instanceof Use_ || $inner instanceof GroupUse) {
                        $relevant[] = $inner;
                    }
                }
            } elseif ($statement instanceof Use_ || $statement instanceof GroupUse) {
                $relevant[] = $statement;
            }
        }

        $imports = [];

        foreach ($relevant as $use) {
            $prefix = $use instanceof GroupUse ? $use->prefix->toString() : '';
            $items = $use->uses;

            foreach ($items as $item) {
                if ($item->type !== Use_::TYPE_NORMAL && $item->type !== Use_::TYPE_UNKNOWN) {
                    continue;
                }

                $name = $item->name->toString();
                $full = $prefix !== '' ? $prefix . '\\' . $name : $name;
                $alias = $item->alias?->toString() ?? $item->name->getLast();
                $imports[strtolower($alias)] = $full;
            }
        }
        return $imports;
    }

    public function nodeSpan(LocatedClass $located, \PhpParser\Node $node): SourceSpan
    {
        return SourceSpan::fromOffsets(
            $located->file,
            $located->source,
            $node->getStartFilePos(),
            $node->getEndFilePos(),
        );
    }
}
