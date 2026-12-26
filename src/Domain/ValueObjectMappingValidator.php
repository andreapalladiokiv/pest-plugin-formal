<?php

declare(strict_types=1);

namespace Pest\Formal\Domain;

use Pest\Formal\Expression\SourceSpan;
use PhpParser\Node;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\TraitUse;
use ReflectionClass;

/**
 * Validates an explicit immutable value-object mapping against the exact PHP
 * class source. Mutable fields, unmapped fields, type/coercion mismatches and
 * malformed signatures fail closed with a source location.
  * @api
  */
final class ValueObjectMappingValidator
{
    public function __construct(
        private readonly ClassSourceLocator $locator = new ClassSourceLocator(),
    ) {}

    /**
     * @param  list<FieldMapping>  $mappings
     */
    public function validate(string $class, array $mappings): ValueObjectMapping
    {
        $located = $this->locator->locate($class);
        $classNode = $located->classNode;

        if (! $classNode instanceof Class_) {
            throw new DomainDefinitionException(
                $located->span,
                "Value object {$class} source does not contain a class declaration.",
            );
        }

        if (! class_exists($class)) {
            throw new DomainDefinitionException(
                $located->span,
                "Value object {$class} is not a loadable class.",
            );
        }

        $reflection = new ReflectionClass($class);

        if ($classNode->extends !== null) {
            throw new DomainDefinitionException(
                $located->span,
                "Value object {$class} extends {$classNode->extends->toString()}; inherited state is not supported by explicit value-object mappings because structural equality must cover every field.",
            );
        }

        if (! $classNode->isFinal()) {
            throw new DomainDefinitionException(
                $located->span,
                "Value object {$class} must be a final class so its immutable field set cannot be subclassed.",
            );
        }

        $readonlyClass = $classNode->isReadonly();
        $properties = [];
        $constructorParams = [];
        $constructorNode = null;

        foreach ($classNode->stmts as $statement) {
            if ($statement instanceof TraitUse) {
                $traitNames = implode(', ', array_map(
                    static fn(Name $trait): string => $trait->toString(),
                    $statement->traits,
                ));

                throw new DomainDefinitionException(
                    $this->locator->nodeSpan($located, $statement),
                    "Value object {$class} uses trait {$traitNames}; trait state is not supported by explicit value-object mappings because structural equality must cover every field.",
                );
            }

            if ($statement instanceof Property) {
                $propertySpan = $this->locator->nodeSpan($located, $statement);

                if ($statement->isStatic()) {
                    throw new DomainDefinitionException(
                        $propertySpan,
                        'Static properties are not immutable value-object state and cannot be mapped.',
                    );
                }

                foreach ($statement->props as $propertyItem) {
                    $name = $propertyItem->name->toString();
                    $readonly = $readonlyClass || $statement->isReadonly();

                    if (! $readonly) {
                        throw new DomainDefinitionException(
                            $propertySpan,
                            "Mutable field \${$name} on {$class} is not readonly; value objects reject mutable fields.",
                        );
                    }

                    if ($statement->type === null) {
                        throw new DomainDefinitionException(
                            $propertySpan,
                            "Field \${$name} on {$class} has no declared type; implicit conversions outside the mapping are rejected.",
                        );
                    }

                    $type = $this->declaredType($located, $statement->type, $class);
                    $properties[$name] = [
                        'name' => $name,
                        'span' => $propertySpan,
                        'typeSpan' => $type['span'],
                        'type' => $type,
                    ];
                }

                continue;
            }

            if ($statement instanceof ClassMethod && strtolower($statement->name->toString()) === '__construct') {
                $constructorNode = $statement;

                foreach ($statement->getParams() as $param) {
                    if (! $param->var instanceof Node\Expr\Variable || ! is_string($param->var->name)) {
                        throw new DomainDefinitionException(
                            $this->locator->nodeSpan($located, $param),
                            'Only simple named constructor parameters are supported by explicit value-object mappings.',
                        );
                    }

                    $name = $param->var->name;
                    $paramSpan = $this->locator->nodeSpan($located, $param);
                    $promoted = $param->flags !== 0;

                    if ($param->byRef || $param->variadic) {
                        throw new DomainDefinitionException(
                            $paramSpan,
                            "Constructor parameter \${$name} must not be passed by reference or be variadic.",
                        );
                    }

                    if ($param->default !== null) {
                        throw new DomainDefinitionException(
                            $paramSpan,
                            "Constructor parameter \${$name} must not have a default value; map every field explicitly.",
                        );
                    }

                    if ($param->type === null) {
                        throw new DomainDefinitionException(
                            $paramSpan,
                            "Constructor parameter \${$name} has no declared type; implicit conversions outside the mapping are rejected.",
                        );
                    }

                    $type = $this->declaredType($located, $param->type, $class);

                    if ($promoted) {
                        $readonly = $readonlyClass || $param->isReadonly();

                        if (! $readonly) {
                            throw new DomainDefinitionException(
                                $paramSpan,
                                "Mutable promoted field \${$name} on {$class} is not readonly; value objects reject mutable fields.",
                            );
                        }

                        $properties[$name] = [
                            'name' => $name,
                            'span' => $paramSpan,
                            'typeSpan' => $type['span'],
                            'type' => $type,
                            'promoted' => true,
                        ];
                    } else {
                        $constructorParams[$name] = [
                            'name' => $name,
                            'span' => $paramSpan,
                            'type' => $type,
                        ];
                    }
                }
            }
        }

        unset($constructorNode);

        $seenFields = [];
        $seenProperties = [];
        $mappedProperties = [];
        $fields = [];

        foreach ($mappings as $mapping) {
            if (isset($seenFields[$mapping->name])) {
                throw new DomainDefinitionException(
                    $mapping->span,
                    "Duplicate explicit mapping for field {$mapping->name} on {$class}.",
                );
            }

            $seenFields[$mapping->name] = true;

            if (isset($seenProperties[$mapping->property])) {
                throw new DomainDefinitionException(
                    $mapping->span,
                    "Property \${$mapping->property} on {$class} is mapped more than once.",
                );
            }

            $seenProperties[$mapping->property] = true;

            if (! isset($properties[$mapping->property])) {
                $available = implode(', ', array_keys($properties));
                throw new DomainDefinitionException(
                    $mapping->span,
                    "Mapped field {$mapping->name} refers to unknown property \${$mapping->property} on {$class}; mapped properties: "
                    . ($available === '' ? '(none)' : $available) . '.',
                );
            }

            $property = $properties[$mapping->property];
            $this->assertTypeMatches($mapping->type, $property['type'], $property['typeSpan'], $mapping->name, $class);
            $mappedProperties[$mapping->property] = true;
            $fields[] = new ValueObjectField(
                name: $mapping->name,
                property: $mapping->property,
                type: $mapping->type,
                span: $property['span'],
                mappingSpan: $mapping->span,
                declaredPhpType: $property['type']['label'],
            );
        }

        foreach ($properties as $name => $property) {
            if (! isset($mappedProperties[$name])) {
                throw new DomainDefinitionException(
                    $property['span'],
                    "Property \${$name} on {$class} is not covered by the explicit value-object mapping.",
                );
            }
        }

        foreach ($constructorParams as $name => $param) {
            if (! isset($mappedProperties[$name]) || ! isset($seenProperties[$name])) {
                throw new DomainDefinitionException(
                    $param['span'],
                    "Constructor parameter \${$name} on {$class} is not covered by the explicit value-object mapping.",
                );
            }

            $field = null;

            foreach ($fields as $candidate) {
                if ($candidate->property === $name) {
                    $field = $candidate;

                    break;
                }
            }

            if ($field !== null) {
                $this->assertTypeMatches($field->type, $param['type'], $param['span'], $field->name, $class);
            }
        }

        return ValueObjectMapping::fromValidated(
            class: $class,
            shortName: $reflection->getShortName(),
            file: $located->file,
            span: $located->span,
            fields: $fields,
        );
    }

    /**
     * @return array{kind: string, className: ?string, label: string, span: SourceSpan}
     */
    private function declaredType(LocatedClass $located, Node $typeNode, string $selfClass): array
    {
        $span = $this->locator->nodeSpan($located, $typeNode);

        if ($typeNode instanceof Identifier) {
            $name = strtolower($typeNode->toString());

            return match ($name) {
                'int' => ['kind' => 'int', 'className' => null, 'label' => 'int', 'span' => $span],
                'bool' => ['kind' => 'bool', 'className' => null, 'label' => 'bool', 'span' => $span],
                'self', 'static' => ['kind' => 'class', 'className' => $selfClass, 'label' => 'self', 'span' => $span],
                default => ['kind' => 'other', 'className' => null, 'label' => $typeNode->toString(), 'span' => $span],
            };
        }

        if ($typeNode instanceof Name) {
            $raw = $typeNode->toString();

            if (in_array(strtolower($raw), ['self', 'static'], true)) {
                return ['kind' => 'class', 'className' => $selfClass, 'label' => $raw, 'span' => $span];
            }

            $resolved = ltrim($raw, '\\');

            if (enum_exists($resolved)) {
                return ['kind' => 'enum', 'className' => FiniteEnum::fromClass($resolved)->class, 'label' => $resolved, 'span' => $span];
            }

            if (class_exists($resolved)) {
                return ['kind' => 'class', 'className' => (new ReflectionClass($resolved))->getName(), 'label' => $resolved, 'span' => $span];
            }

            return ['kind' => 'other', 'className' => null, 'label' => $raw, 'span' => $span];
        }

        return ['kind' => 'other', 'className' => null, 'label' => 'unsupported type', 'span' => $span];
    }

    /**
     * @param  array{kind: string, className: ?string, label: string, span: SourceSpan}  $declared
     */
    private function assertTypeMatches(
        MappedType $mapped,
        array $declared,
        SourceSpan $span,
        string $fieldName,
        string $class,
    ): void {
        $matches = match ($mapped->kind) {
            MappedTypeKind::Integer => $declared['kind'] === 'int',
            MappedTypeKind::Boolean => $declared['kind'] === 'bool',
            MappedTypeKind::Enum => $declared['kind'] === 'enum'
                && $declared['className'] !== null
                && $mapped->className !== null
                && strcasecmp($declared['className'], $mapped->className) === 0,
            MappedTypeKind::ValueObject => $declared['kind'] === 'class'
                && $declared['className'] !== null
                && $mapped->className !== null
                && strcasecmp($declared['className'], $mapped->className) === 0,
        };

        if (! $matches) {
            throw new DomainDefinitionException(
                $span,
                "Type mismatch for mapped field {$fieldName} on {$class}: mapping expects {$mapped->describe()}, but PHP declares {$declared['label']}; implicit conversions outside the explicit mapping are rejected.",
            );
        }
    }
}
