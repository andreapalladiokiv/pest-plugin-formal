<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Domain\ClassSourceLocator;
use Pest\Formal\Domain\LocatedClass;
use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Expression\SourceSpan;
use PhpParser\Node\Attribute;
use PhpParser\Node\Stmt\ClassLike;
use ReflectionClass;

/**
 * Collects invariant attribute AST nodes from a class, its parent classes and
 * its used traits. Unsupported placements (enum, interface) fail closed with
 * the exact attribute source location.
 *
 * @internal
 */
final class InvariantSourceCollector
{
    public function __construct(
        private readonly ClassSourceLocator $locator = new ClassSourceLocator(),
    ) {}

    /**
     * @return list<array{owner: string, receiver: string, constantClass: string, located: LocatedClass, attribute: Attribute, span: SourceSpan}>
     */
    public function collect(string $class): array
    {
        $normalized = ltrim(trim($class), '\\');

        if ($normalized === '' || (! class_exists($normalized) && ! enum_exists($normalized) && ! interface_exists($normalized) && ! trait_exists($normalized))) {
            throw new ParseException(null, "Invariant discovery requires a declared class; {$class} was not found.");
        }

        if (interface_exists($normalized)) {
            $this->refuseInterfaceOrEnum($normalized, true);

            return [];
        }

        if (enum_exists($normalized)) {
            $this->refuseInterfaceOrEnum($normalized, false);

            return [];
        }

        /** @var class-string $classString */
        $classString = $normalized;
        $target = (new ReflectionClass($classString))->getName();
        /** @var list<array{owner: string, receiver: string, constantClass: string, located: LocatedClass, attribute: Attribute, span: SourceSpan}> $declarations */
        $declarations = [];
        $visited = [];
        $reflection = new ReflectionClass($target);

        for ($current = $reflection; $current !== false; $current = $current->getParentClass()) {
            $this->collectClassLike($current, $target, $current->getName(), $declarations, $visited);
        }

        return $declarations;
    }

    private function refuseInterfaceOrEnum(string $class, bool $interface): void
    {
        /** @var class-string $classString */
        $classString = $class;
        $reflection = new ReflectionClass($classString);
        $label = $interface ? 'interface' : 'enum';
        $located = $this->locateIfPossible($class);
        $attribute = $located !== null ? $this->invariantAttributes($located->classNode)[0] ?? null : null;
        $attributeOwner = $located;

        if ($attribute === null && ! $interface) {
            foreach ($this->allTraits($reflection, []) as $trait) {
                $traitLocated = $this->locateIfPossible($trait->getName());

                if ($traitLocated === null) {
                    continue;
                }

                $attributes = $this->invariantAttributes($traitLocated->classNode);

                if ($attributes !== []) {
                    $attribute = $attributes[0];
                    $attributeOwner = $traitLocated;

                    break;
                }
            }
        }

        if ($attribute === null) {
            if ($located === null) {
                foreach ($reflection->getAttributes() as $reflectionAttribute) {
                    if ($this->isInvariantAttributeName($reflectionAttribute->getName())) {
                        throw new ParseException(
                            $this->reflectionFallbackSpan($reflection),
                            "Invariant attribute cannot be used on {$label} {$reflection->getName()}; invariants apply only to classes with fields.",
                        );
                    }
                }
            }

            return;
        }

        $span = $attribute->getStartFilePos() >= 0
            ? $this->attributeSpan($attributeOwner, $attribute)
            : $this->reflectionFallbackSpan($reflection);

        throw new ParseException(
            $span,
            "Invariant attribute cannot be used on {$label} {$reflection->getName()}; invariants apply only to classes with fields.",
        );
    }

    /**
     * @param  ReflectionClass<object>  $type
     * @param  list<array{owner: string, receiver: string, constantClass: string, located: LocatedClass, attribute: Attribute, span: SourceSpan}>  $declarations
     * @param  array<string, true>  $visited
     */
    private function collectClassLike(
        ReflectionClass $type,
        string $target,
        string $usingClass,
        array &$declarations,
        array &$visited,
    ): void {
        $key = strtolower($type->getName());

        if (isset($visited[$key])) {
            return;
        }

        $visited[$key] = true;
        $located = $this->locateIfPossible($type->getName());

        if ($located === null) {
            foreach ($type->getAttributes() as $reflectionAttribute) {
                if ($this->isInvariantAttributeName($reflectionAttribute->getName())) {
                    throw new ParseException(
                        $this->reflectionFallbackSpan($type),
                        "Invariant attribute on {$type->getName()} cannot be resolved: its PHP source is not readable.",
                    );
                }
            }
        } else {
            foreach ($this->invariantAttributes($located->classNode) as $attribute) {
                $declarations[] = [
                    'owner' => $type->getName(),
                    'receiver' => $target,
                    'constantClass' => $this->isTrait($type) ? $usingClass : $type->getName(),
                    'located' => $located,
                    'attribute' => $attribute,
                    'span' => $this->attributeSpan($located, $attribute),
                ];
            }
        }

        foreach ($type->getTraits() as $trait) {
            $this->collectClassLike($trait, $target, $usingClass, $declarations, $visited);
        }
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     */
    private function isTrait(ReflectionClass $reflection): bool
    {
        return $reflection->isTrait();
    }

    /**
     * @return list<Attribute>
     */
    private function invariantAttributes(ClassLike $classNode): array
    {
        $attributes = [];

        foreach ($classNode->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($this->isInvariantAttributeName($attribute->name->toString())) {
                    $attributes[] = $attribute;
                }
            }
        }

        return $attributes;
    }

    private function isInvariantAttributeName(string $name): bool
    {
        return strcasecmp(ltrim($name, '\\'), Invariant::class) === 0;
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     * @param  array<string, true>  $visited
     * @return list<ReflectionClass<object>>
     */
    private function allTraits(ReflectionClass $reflection, array $visited): array
    {
        $traits = [];

        foreach ($reflection->getTraits() as $trait) {
            $key = strtolower($trait->getName());

            if (isset($visited[$key])) {
                continue;
            }

            $visited[$key] = true;
            $traits[] = $trait;
            $traits = [...$traits, ...$this->allTraits($trait, $visited)];
        }

        return $traits;
    }

    private function locateIfPossible(string $class): ?LocatedClass
    {
        try {
            return $this->locator->locate($class);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function attributeSpan(LocatedClass $located, Attribute $attribute): SourceSpan
    {
        return SourceSpan::fromOffsets(
            $located->file,
            $located->source,
            $attribute->getStartFilePos(),
            $attribute->getEndFilePos(),
        );
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     */
    private function reflectionFallbackSpan(ReflectionClass $reflection): SourceSpan
    {
        $file = $reflection->getFileName();
        $start = $reflection->getStartLine();

        return new SourceSpan(
            $file === false ? $reflection->getName() : $file,
            max(1, $start === false ? 1 : $start),
            1,
            max(1, $reflection->getEndLine() === false ? 1 : $reflection->getEndLine()),
            1,
        );
    }
}
