<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use InvalidArgumentException;
use Pest\Formal\Expression\SourceSpan;

/**
 * @api
 */
final readonly class ValueObjectMapping
{
    public const string LEAN_TYPE_PREFIX = 'PestFormalValueObject_';

    /**
     * @param  list<ValueObjectField>  $fields
     */
    private function __construct(
        public string $class,
        public string $shortName,
        public string $file,
        public SourceSpan $span,
        public array $fields,
    ) {}

    public static function define(string $class, ?ClassSourceLocator $locator = null): ValueObjectMappingBuilder
    {
        $normalized = ltrim(trim($class), '\\');

        if ($normalized === '') {
            throw new InvalidArgumentException('Value-object class name must not be empty.');
        }

        return new ValueObjectMappingBuilder($normalized, $locator ?? new ClassSourceLocator());
    }

    /**
     * @param  list<ValueObjectField>  $fields
     */
    public static function fromValidated(string $class, string $shortName, string $file, SourceSpan $span, array $fields): self
    {
        return new self($class, $shortName, $file, $span, $fields);
    }

    /**
     * @return list<string>
     */
    public function fieldNames(): array
    {
        return array_map(static fn(ValueObjectField $field): string => $field->name, $this->fields);
    }

    public function hasField(string $name): bool
    {
        foreach ($this->fields as $field) {
            if ($field->name === $name) {
                return true;
            }
        }

        return false;
    }

    public function field(string $name): ValueObjectField
    {
        foreach ($this->fields as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        throw new InvalidArgumentException("Unknown mapped field {$name} on {$this->class}.");
    }

    public function propertyFor(string $fieldName): string
    {
        return $this->field($fieldName)->property;
    }

    public function leanTypeName(): string
    {
        return self::leanTypeNameForShortName($this->shortName);
    }

    public static function leanTypeNameForShortName(string $shortName): string
    {
        $sanitized = preg_replace('/[^A-Za-z0-9_]/', '_', $shortName) ?? 'ValueObject';
        $sanitized = trim($sanitized, '_');

        if ($sanitized === '') {
            $sanitized = 'ValueObject';
        }

        if (preg_match('/^[0-9]/', $sanitized) === 1) {
            $sanitized = 'ValueObject_' . $sanitized;
        }

        return self::LEAN_TYPE_PREFIX . ucfirst($sanitized);
    }

    public function describe(): string
    {
        $fields = implode(', ', array_map(static fn(ValueObjectField $field): string => $field->name . ': ' . $field->type->describe(), $this->fields));

        return "value object {$this->class} [{$fields}] at {$this->span->format()}";
    }
}
