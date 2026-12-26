<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use Closure;
use Pest\Formal\Expression\SourceSpan;

/**
 * @api
 */
final class ValueObjectMappingBuilder
{
    /** @var list<FieldMapping> */
    private array $fields = [];

    private ?string $factoryMethod = null;

    private ?Closure $factoryClosure = null;

    public function __construct(
        private readonly string $class,
        private readonly ClassSourceLocator $locator = new ClassSourceLocator(),
    ) {}

    /**
     * Maps one domain field explicitly to a PHP property and/or a public
     * zero-argument accessor method. Column names default to the PHP property
     * name; an alternate property may be named explicitly, and an accessor
     * method reads hidden fields without a wrapper.
     */
    public function field(
        string $name,
        MappedType $type,
        ?string $property = null,
        ?string $accessor = null,
    ): self {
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

        if ($accessor !== null && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $accessor) !== 1) {
            throw new \InvalidArgumentException("Invalid value-object accessor method name: {$accessor}");
        }

        $this->fields[] = new FieldMapping($name, $property, $type, $this->callerSpan(), $accessor);

        return $this;
    }

    public function integer(string $name, ?string $property = null, ?string $accessor = null): self
    {
        return $this->field($name, MappedType::integer(), $property, $accessor);
    }

    public function boolean(string $name, ?string $property = null, ?string $accessor = null): self
    {
        return $this->field($name, MappedType::boolean(), $property, $accessor);
    }

    public function enum(string $name, string $enumClass, ?string $property = null, ?string $accessor = null): self
    {
        return $this->field($name, MappedType::enum($enumClass), $property, $accessor);
    }

    public function valueObject(string $name, string $class, ?string $property = null, ?string $accessor = null): self
    {
        return $this->field($name, MappedType::valueObject($class), $property, $accessor);
    }

    /**
     * Names a public static factory method on the mapped class that receives
     * mapped field values in mapping order, instead of invoking the
     * constructor. A closure factory is called with the same values.
     */
    public function factory(string|callable $factory): self
    {
        if (is_string($factory)) {
            $factory = ltrim(trim($factory), '\\');

            if (str_contains($factory, '::')) {
                [$class, $method] = explode('::', $factory, 2);

                if (strcasecmp(ltrim($class, '\\'), $this->class) !== 0) {
                    throw new \InvalidArgumentException(
                        "Value-object factory class {$class} must match mapped class {$this->class}; use a closure factory for another class.",
                    );
                }

                $factory = $method;
            }

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $factory) !== 1) {
                throw new \InvalidArgumentException("Invalid value-object factory method name: {$factory}");
            }

            $this->factoryMethod = $factory;
            $this->factoryClosure = null;

            return $this;
        }

        $this->factoryClosure = $factory instanceof Closure ? $factory : Closure::fromCallable($factory);
        $this->factoryMethod = null;

        return $this;
    }

    public function build(?ValueObjectMappingRegistry $registry = null): ValueObjectMapping
    {
        $mapping = (new ValueObjectMappingValidator($this->locator))->validate(
            $this->class,
            $this->fields,
            $this->factoryMethod,
            $this->factoryClosure,
        );

        if ($registry !== null) {
            $registry->register($mapping);
        }

        return $mapping;
    }

    private function callerSpan(): SourceSpan
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (! isset($frame['file'], $frame['line'])) {
                continue;
            }

            if (str_contains($frame['file'], DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Domain' . DIRECTORY_SEPARATOR)) {
                continue;
            }

            return new SourceSpan($frame['file'], max(1, $frame['line']), 1, max(1, $frame['line']), 1);
        }

        return new SourceSpan('unknown', 1, 1, 1, 1);
    }
}
