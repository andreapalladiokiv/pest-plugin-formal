<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use InvalidArgumentException;
use Pest\Formal\Expression\SourceSpan;
use PhpParser\Error as PhpParserError;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use ReflectionClass;

/**
 * Locates the exact PHP class AST and source text without executing the class.
 * Shared by value-object mapping validation and domain contract resolution.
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

        $parser = (new ParserFactory)->createForNewestSupportedVersion();

        try {
            $statements = $parser->parse($source);
        } catch (PhpParserError $error) {
            throw new InvalidArgumentException("Unable to parse {$file}: {$error->getRawMessage()}");
        }

        if ($statements === null) {
            throw new InvalidArgumentException("Unable to parse {$file}.");
        }

        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        $statements = $traverser->traverse($statements);
        $classNode = null;

        foreach ((new NodeFinder)->findInstanceOf($statements, Class_::class) as $candidate) {
            if ($candidate->namespacedName !== null
                && strcasecmp($candidate->namespacedName->toString(), $normalized) === 0) {
                $classNode = $candidate;

                break;
            }
        }

        if (! $classNode instanceof Class_) {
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
        );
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
