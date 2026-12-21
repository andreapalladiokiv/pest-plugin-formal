<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use Pest\Formal\Expression\SourceSpan;

/**
 * @api
 */
final class ValueObjectMappingBuilder
{
    /** @var list<FieldMapping> */
    private array $fields = [];

    public function __construct(
        private readonly string $class,
        private readonly ClassSourceLocator $locator = new ClassSourceLocator,
    ) {}

    /**
     * Maps one domain field explicitly to a PHP property. Column names default
     * to the PHP property name; an alternate property may be named explicitly.
     */
    public function field(string $name, MappedType $type, ?string $property = null): self
    {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('Value-object field name must not be empty.');
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new \InvalidArgumentException("Invalid value-object field name: {$name}");
        }

        $property ??= $name;

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $property) !== 1) {
            throw new \InvalidArgumentException("Invalid value-object property name: {$property}");
        }

        $this->fields[] = new FieldMapping($name, $property, $type, $this->callerSpan());

        return $this;
    }

    public function integer(string $name, ?string $property = null): self
    {
        return $this->field($name, MappedType::integer(), $property);
    }

    public function boolean(string $name, ?string $property = null): self
    {
        return $this->field($name, MappedType::boolean(), $property);
    }

    public function enum(string $name, string $enumClass, ?string $property = null): self
    {
        return $this->field($name, MappedType::enum($enumClass), $property);
    }

    public function valueObject(string $name, string $class, ?string $property = null): self
    {
        return $this->field($name, MappedType::valueObject($class), $property);
    }

    public function build(?ValueObjectMappingRegistry $registry = null): ValueObjectMapping
    {
        $mapping = (new ValueObjectMappingValidator($this->locator))->validate($this->class, $this->fields);

        if ($registry !== null) {
            $registry->register($mapping);
        }

        return $mapping;
    }

    private function callerSpan(): SourceSpan
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (! isset($frame['file'], $frame['line']) || ! is_string($frame['file'])) {
                continue;
            }

            if (str_contains($frame['file'], DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'Domain'.DIRECTORY_SEPARATOR)) {
                continue;
            }

            return new SourceSpan($frame['file'], max(1, (int) $frame['line']), 1, max(1, (int) $frame['line']), 1);
        }

        return new SourceSpan('unknown', 1, 1, 1, 1);
    }
}
