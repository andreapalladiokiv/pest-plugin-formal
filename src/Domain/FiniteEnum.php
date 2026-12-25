<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use InvalidArgumentException;
use Pest\Formal\Expression\SourceSpan;
use PhpParser\Error as PhpParserError;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use ReflectionEnum;

/**
 * Finite PHP enum description mapped to distinct Lean constructors. Case
 * names are preserved as constructor identities; case order follows the PHP
 * declaration so exhaustiveness diagnostics are deterministic.
  * @api
  */
final class FiniteEnum
{
    /** @var array<string, self> */
    private static array $cache = [];

    private ?string $leanTypeName = null;

    /** @var array<string, string>|null */
    private ?array $leanConstructorNames = null;

    /**
     * @param  list<EnumCaseDefinition>  $cases
     */
    private function __construct(
        public readonly string $class,
        public readonly string $shortName,
        public readonly string $file,
        public readonly SourceSpan $span,
        public readonly array $cases,
    ) {}

    public static function fromClass(string $class): self
    {
        $normalized = ltrim(trim($class), '\\');

        if ($normalized === '') {
            throw new InvalidArgumentException('Finite enum class name must not be empty.');
        }

        $cacheKey = strtolower($normalized);

        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        if (! enum_exists($normalized)) {
            throw new InvalidArgumentException("Class {$normalized} is not a declared PHP enum.");
        }

        $reflection = new ReflectionEnum($normalized);
        $normalized = $reflection->getName();
        $cacheKey = strtolower($normalized);

        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        $reflectedNames = array_map(
            static fn (\ReflectionEnumUnitCase $case): string => $case->getName(),
            $reflection->getCases(),
        );
        $file = $reflection->getFileName();

        if ($file === false || ! is_file($file)) {
            throw new InvalidArgumentException("Unable to read source file for enum {$normalized}.");
        }

        $source = file_get_contents($file);

        if ($source === false) {
            throw new InvalidArgumentException("Unable to read source file for enum {$normalized}.");
        }

        $parser = (new ParserFactory)->createForNewestSupportedVersion();

        try {
            $statements = $parser->parse($source);
        } catch (PhpParserError $error) {
            throw new InvalidArgumentException("Unable to parse enum {$normalized}: {$error->getRawMessage()}");
        }

        if ($statements === null) {
            throw new InvalidArgumentException("Unable to parse enum {$normalized} source.");
        }

        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        $statements = $traverser->traverse($statements);
        $enumNode = null;

        foreach ((new NodeFinder)->findInstanceOf($statements, Enum_::class) as $candidate) {
            if ($candidate->namespacedName !== null
                && strcasecmp($candidate->namespacedName->toString(), $normalized) === 0) {
                $enumNode = $candidate;

                break;
            }
        }

        if (! $enumNode instanceof Enum_) {
            throw new InvalidArgumentException("Unable to locate enum declaration {$normalized} in {$file}.");
        }

        $cases = [];
        $sourceCaseNames = [];

        foreach ($enumNode->stmts as $statement) {
            if (! $statement instanceof EnumCase) {
                continue;
            }

            $name = $statement->name->toString();
            $sourceCaseNames[] = $name;
            $cases[] = new EnumCaseDefinition(
                $name,
                SourceSpan::fromOffsets(
                    $file,
                    $source,
                    $statement->getStartFilePos(),
                    $statement->getEndFilePos(),
                ),
            );
        }

        if ($sourceCaseNames !== $reflectedNames) {
            throw new InvalidArgumentException(sprintf(
                'Enum %s source cases [%s] do not match loaded reflection cases [%s]; reload the file before modelling.',
                $normalized,
                implode(', ', $sourceCaseNames),
                implode(', ', $reflectedNames),
            ));
        }

        $definition = new self(
            $normalized,
            $reflection->getShortName(),
            $file,
            SourceSpan::fromOffsets(
                $file,
                $source,
                $enumNode->getStartFilePos(),
                $enumNode->getEndFilePos(),
            ),
            $cases,
        );

        return self::$cache[$cacheKey] = $definition;
    }

    public static function clearCache(): void
    {
        self::$cache = [];
    }

    /**
     * @return list<string>
     */
    public function caseNames(): array
    {
        return array_map(static fn (EnumCaseDefinition $case): string => $case->name, $this->cases);
    }

    public function hasCase(string $name): bool
    {
        foreach ($this->cases as $case) {
            if ($case->name === $name) {
                return true;
            }
        }

        return false;
    }

    public function case(string $name): EnumCaseDefinition
    {
        foreach ($this->cases as $case) {
            if ($case->name === $name) {
                return $case;
            }
        }

        throw new InvalidArgumentException("Unknown case {$name} on enum {$this->class}.");
    }

    public function leanTypeName(): string
    {
        if ($this->leanTypeName === null) {
            $sanitized = preg_replace('/[^A-Za-z0-9_]/', '_', $this->shortName) ?? 'Enum';
            $sanitized = trim($sanitized, '_');

            if ($sanitized === '') {
                $sanitized = 'Enum';
            }

            if (preg_match('/^[0-9]/', $sanitized) === 1) {
                $sanitized = 'Enum_'.$sanitized;
            }

            $this->leanTypeName = ucfirst($sanitized);
        }

        return $this->leanTypeName;
    }

    public function leanConstructorName(string $caseName): string
    {
        if ($this->leanConstructorNames === null) {
            $names = [];
            $used = [];
            $index = 0;

            foreach ($this->cases as $case) {
                $base = preg_replace('/[^A-Za-z0-9_]/', '_', $case->name) ?? 'case';
                $base = trim($base, '_');
                $base = strtoupper($base) === $base ? strtolower($base) : lcfirst($base);

                if ($base === '' || preg_match('/^[0-9]/', $base) === 1) {
                    $base = 'case_'.$base;
                }

                if (in_array($base, self::LEAN_RESERVED, true)) {
                    $base .= '_';
                }

                $candidate = $base;

                while (isset($used[$candidate])) {
                    $index++;
                    $candidate = $base.'_'.$index;
                }

                $used[$candidate] = true;
                $names[$case->name] = $candidate;
            }

            $this->leanConstructorNames = $names;
        }

        return $this->leanConstructorNames[$caseName]
            ?? throw new InvalidArgumentException("Unknown case {$caseName} on enum {$this->class}.");
    }

    public function leanConstructor(string $caseName): string
    {
        return $this->leanTypeName().'.'.$this->leanConstructorName($caseName);
    }

    /**
     * Deterministic inductive declaration used by generated obligations.
     */
    public function leanSource(): string
    {
        $lines = ["inductive {$this->leanTypeName()} where"];

        foreach ($this->cases as $case) {
            $lines[] = '  | '.$this->leanConstructorName($case->name);
        }

        $lines[] = '  deriving DecidableEq, BEq, Repr';

        return implode("\n", $lines);
    }

    private const array LEAN_RESERVED = [
        'match', 'with', 'fun', 'let', 'in', 'if', 'then', 'else', 'where',
        'do', 'by', 'sorry', 'true', 'false', 'Type', 'Prop', 'Sort', 'end',
        'have', 'show', 'from', 'at', 'as', 'open', 'import', 'namespace',
    ];
}
