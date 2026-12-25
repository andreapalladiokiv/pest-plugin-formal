<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use InvalidArgumentException;

/**
 * Registry of opt-in value-object mappings. Validation resolves nested
 * value-object references and reports dependency cycles with field locations.
  * @api
  */
final class ValueObjectMappingRegistry
{
    /** @var array<string, ValueObjectMapping> */
    private array $mappings = [];

    public function register(ValueObjectMapping $mapping): self
    {
        $key = strtolower($mapping->class);

        if (isset($this->mappings[$key])) {
            throw new DomainDefinitionException(
                $mapping->span,
                "Duplicate value-object mapping for {$mapping->class}.",
            );
        }

        $this->mappings[$key] = $mapping;

        return $this;
    }

    public function has(string $class): bool
    {
        return isset($this->mappings[strtolower(ltrim($class, '\\'))]);
    }

    public function mapping(string $class): ?ValueObjectMapping
    {
        return $this->mappings[strtolower(ltrim($class, '\\'))] ?? null;
    }

    public function require(string $class, ?\Pest\Formal\Expression\SourceSpan $referenceSpan = null): ValueObjectMapping
    {
        $mapping = $this->mapping($class);

        if ($mapping !== null) {
            return $mapping;
        }

        $span = $referenceSpan ?? new \Pest\Formal\Expression\SourceSpan('unknown', 1, 1, 1, 1);
        throw new DomainDefinitionException(
            $span,
            "No explicit value-object mapping is registered for {$class}; mappings are opt-in.",
        );
    }

    /**
     * @return list<ValueObjectMapping>
     */
    public function all(): array
    {
        return array_values($this->mappings);
    }

    /**
     * Resolves every nested value-object reference and rejects cycles. Cycle
     * diagnostics point at the field edge closing the cycle.
     */
    public function validate(): void
    {
        $state = [];
        $stack = [];

        foreach ($this->mappings as $mapping) {
            $this->visit($mapping, $state, $stack);
        }
    }

    /**
     * @param  array<string, int>  $state
     * @param  list<array{class: string, field: ?ValueObjectField}>  $stack
     */
    private function visit(ValueObjectMapping $mapping, array &$state, array &$stack): void
    {
        $key = strtolower($mapping->class);

        if (($state[$key] ?? 0) === 2) {
            return;
        }

        if (($state[$key] ?? 0) === 1) {
            $path = array_map(
                static fn (array $entry): string => $entry['class'],
                $stack,
            );
            $path[] = $mapping->class;
            $edge = $stack[count($stack) - 1]['field'] ?? null;
            $span = $edge !== null ? $edge->span : $mapping->span;
            throw new DomainDefinitionException(
                $span,
                'Cyclic value-object field mapping: '.implode(' -> ', $path).'.',
            );
        }

        $state[$key] = 1;
        $stack[] = ['class' => $mapping->class, 'field' => null];

        foreach ($mapping->fields as $field) {
            if ($field->type->kind !== MappedTypeKind::ValueObject) {
                continue;
            }

            $targetClass = (string) $field->type->className;
            $target = $this->mapping($targetClass);

            if ($target === null) {
                throw new DomainDefinitionException(
                    $field->span,
                    "Field {$field->name} on {$mapping->class} references unmapped value object {$targetClass}; register an explicit mapping.",
                );
            }

            $targetKey = strtolower($target->class);

            if (($state[$targetKey] ?? 0) === 1) {
                $startIndex = null;

                foreach ($stack as $index => $entry) {
                    if (strcasecmp($entry['class'], $target->class) === 0) {
                        $startIndex = $index;

                        break;
                    }
                }

                $path = array_map(
                    static fn (array $entry): string => $entry['class'],
                    $startIndex === null ? $stack : array_slice($stack, $startIndex),
                );
                $path[] = $target->class;
                throw new DomainDefinitionException(
                    $field->span,
                    "Cyclic value-object field mapping at {$mapping->class}.{$field->name}: ".implode(' -> ', $path).'.',
                );
            }

            $lastIndex = array_key_last($stack);

            if ($lastIndex !== null) {
                $stack[$lastIndex]['field'] = $field;
            }

            $this->visit($target, $state, $stack);
        }

        array_pop($stack);
        $state[$key] = 2;
    }
}
